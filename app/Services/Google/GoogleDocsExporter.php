<?php

namespace App\Services\Google;

use App\Models\CrawledStory;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates a Google Doc in the user's Drive containing the crawled story's
 * synopsis. Uses the Docs REST API directly (no SDK dependency).
 *
 * Permissions: relies on the `drive.file` scope obtained via GoogleOAuth.
 * That scope ONLY lets us create + edit files our app made — it can't read
 * the user's other Drive content. Less alarming on the consent screen.
 *
 * Doc structure:
 *   Title:        {Story title} — from crawled
 *   Heading 1:    Author: ...
 *   Heading 2:    Synopsis
 *   Body:         The extracted synopsis text
 *   Footer line:  Source: {url}  ·  Crawled: {date}
 */
class GoogleDocsExporter
{
    protected const DOCS_API = 'https://docs.googleapis.com/v1/documents';

    public function __construct(protected GoogleOAuth $oauth)
    {
    }

    /**
     * Create a Google Doc from the story. Returns the same story with
     * `google_doc_id`, `google_doc_url`, `exported_at`, and `status`
     * already saved.
     *
     * @throws RuntimeException if user has no Google connection, or the
     *                          API rejects the create / update.
     */
    public function export(CrawledStory $story, User $user): CrawledStory
    {
        $accessToken = $this->oauth->accessTokenFor($user);

        // Step 1: create an empty document with the title.
        $title = $this->buildDocTitle($story);
        $createResponse = Http::withToken($accessToken)
            ->acceptJson()
            ->post(self::DOCS_API, [
                'title' => $title,
            ]);

        if (! $createResponse->successful()) {
            throw new RuntimeException(
                'Google Docs API rejected the create call (HTTP ' . $createResponse->status() . '): '
                . Str::limit($createResponse->body(), 200),
            );
        }

        $docId = (string) ($createResponse->json('documentId') ?? '');
        if ($docId === '') {
            throw new RuntimeException('Google created a doc but returned no documentId.');
        }

        // Step 2: batch-update — insert the structured content.
        // We insert from the END to the BEGINNING so each insert's index
        // doesn't shift the next one's anchor. Index 1 is the position
        // right after the title that Google auto-inserts.
        $requests = $this->buildContentRequests($story);

        $updateResponse = Http::withToken($accessToken)
            ->acceptJson()
            ->post(self::DOCS_API . "/{$docId}:batchUpdate", [
                'requests' => $requests,
            ]);

        if (! $updateResponse->successful()) {
            // Doc exists but content insertion failed. Save what we have so
            // the user can open the (almost-empty) doc and see for themselves.
            $story->forceFill([
                'google_doc_id'  => $docId,
                'google_doc_url' => $this->buildDocUrl($docId),
                'exported_at'    => now(),
                'status'         => CrawledStory::STATUS_FAILED,
                'error_message'  => 'Doc created but content insert failed: '
                    . Str::limit($updateResponse->body(), 300),
            ])->saveQuietly();

            throw new RuntimeException(
                'Doc created but content insert failed (HTTP ' . $updateResponse->status() . '): '
                . Str::limit($updateResponse->body(), 200),
            );
        }

        $story->forceFill([
            'google_doc_id'  => $docId,
            'google_doc_url' => $this->buildDocUrl($docId),
            'exported_at'    => now(),
            'status'         => CrawledStory::STATUS_EXPORTED,
            'error_message'  => null,
        ])->saveQuietly();

        return $story;
    }

    /**
     * Public preview helper — the same title we'd use, without making any
     * API calls. Lets the UI confirm "this will create a doc called ..."
     * before the user clicks.
     */
    public function previewTitle(CrawledStory $story): string
    {
        return $this->buildDocTitle($story);
    }

    protected function buildDocTitle(CrawledStory $story): string
    {
        $title = trim((string) $story->title);
        if ($title === '') {
            $title = '(untitled story)';
        }
        // Truncate so Drive doesn't reject — Drive file names cap at ~255
        // chars and longer titles look ugly in the file list anyway.
        return Str::limit($title, 200, end: '');
    }

    protected function buildDocUrl(string $docId): string
    {
        return "https://docs.google.com/document/d/{$docId}/edit";
    }

    /**
     * Build the batchUpdate request payload that fills the empty doc with
     * the structured content. We insert all text in a SINGLE block at
     * position 1, then apply formatting (heading styles, bold) over
     * specific character ranges.
     *
     * The final text is plain UTF-8 with \n line breaks (Google accepts
     * those in insertText requests). Markdown / HTML are NOT supported by
     * the Docs API — formatting must be done via updateParagraphStyle and
     * updateTextStyle range operations.
     */
    protected function buildContentRequests(CrawledStory $story): array
    {
        $author   = (string) ($story->author ?: 'Unknown');
        $synopsis = (string) ($story->synopsis ?: '(no synopsis extracted)');
        $source   = (string) $story->source_url;
        $crawledAt = $story->crawled_at?->format('Y-m-d H:i') ?? 'just now';

        // Build the full text we'll insert, in display order. Each \n in
        // the Docs API counts as 1 character toward indices — we use these
        // to compute the offsets for formatting requests below.
        $sections = [
            "Author: {$author}\n",                                       // 0..a
            "\nSynopsis\n",                                              // a..b
            $synopsis . "\n",                                            // b..c
            "\nSource: {$source}  ·  Crawled: {$crawledAt}\n",           // c..d
        ];
        $fullText = implode('', $sections);

        // Compute offsets — doc body starts at index 1 (index 0 is the
        // section break Google auto-creates).
        $start = 1;
        $authorLineEnd   = $start + mb_strlen($sections[0]);
        $synopsisHeadEnd = $authorLineEnd + mb_strlen($sections[1]);
        $synopsisEnd     = $synopsisHeadEnd + mb_strlen($sections[2]);

        return [
            // Insert the entire text payload at the start of the body.
            [
                'insertText' => [
                    'location' => ['index' => $start],
                    'text'     => $fullText,
                ],
            ],
            // "Author: ..." line bolded.
            [
                'updateTextStyle' => [
                    'range' => [
                        'startIndex' => $start,
                        'endIndex'   => $authorLineEnd - 1, // exclude trailing \n
                    ],
                    'textStyle'    => ['bold' => true],
                    'fields'       => 'bold',
                ],
            ],
            // "Synopsis" line as Heading 2.
            [
                'updateParagraphStyle' => [
                    'range' => [
                        'startIndex' => $authorLineEnd + 1, // skip leading \n
                        'endIndex'   => $synopsisHeadEnd,
                    ],
                    'paragraphStyle' => [
                        'namedStyleType' => 'HEADING_2',
                    ],
                    'fields' => 'namedStyleType',
                ],
            ],
        ];
    }
}
