<?php

namespace App\Filament\Resources\CrawledStories\Pages;

use App\Filament\Resources\CrawledStories\CrawledStoryResource;
use App\Models\CrawledStory;
use App\Services\Crawler\StoryCrawler;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateCrawledStory extends CreateRecord
{
    protected static string $resource = CrawledStoryResource::class;

    /**
     * Crawl synchronously on create — UX is "paste URL, hit Save, see the
     * filled-in row immediately". The crawler caps at 15s total per fetch
     * so worst-case the Save action takes that long.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $url = (string) ($data['source_url'] ?? '');

        try {
            $crawled = app(StoryCrawler::class)->crawl($url);

            $data['title']         = $crawled['title'];
            $data['author']        = $crawled['author'];
            $data['synopsis']      = $crawled['synopsis'];
            $data['source_domain'] = $crawled['source_domain'];
            $data['status']        = CrawledStory::STATUS_CRAWLED;
            $data['crawled_at']    = now();
            $data['error_message'] = null;
        } catch (\Throwable $e) {
            // Persist the row anyway so the admin sees the failure and can
            // re-crawl from the list view (maybe after fixing the URL).
            $data['source_domain'] = parse_url($url, PHP_URL_HOST);
            $data['status']        = CrawledStory::STATUS_FAILED;
            $data['error_message'] = $e->getMessage();

            Notification::make()
                ->title('Crawl failed')
                ->body($e->getMessage() . ' — row created in Failed state so you can retry.')
                ->warning()
                ->persistent()
                ->send();
        }

        return $data;
    }
}
