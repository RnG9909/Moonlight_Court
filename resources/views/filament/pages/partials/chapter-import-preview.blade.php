@php
    /** @var array $previews */
    /** @var array $errors */
    /** @var array $chapterStats */
@endphp

<div class="space-y-4">
    @if (! empty($chapterStats))
        @php
            $hasOrphan = ($chapterStats['parent_missing_meta'] ?? 0) > 0
                || ($chapterStats['parent_not_imported_locally'] ?? 0) > 0;
        @endphp

        <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
            <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
                <div class="text-xs text-gray-500 dark:text-gray-400">Linked to local story</div>
                <div class="mt-1 text-xl font-semibold text-emerald-600 dark:text-emerald-400">
                    {{ $chapterStats['parent_linked'] ?? 0 }}
                </div>
            </div>
            <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
                <div class="text-xs text-gray-500 dark:text-gray-400">Orphans re-linked on this run</div>
                <div class="mt-1 text-xl font-semibold text-emerald-600 dark:text-emerald-400">
                    {{ $chapterStats['orphan_relinked'] ?? 0 }}
                </div>
            </div>
            <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
                <div class="text-xs text-gray-500 dark:text-gray-400">Parent meta missing (install plugin)</div>
                <div class="mt-1 text-xl font-semibold text-amber-600 dark:text-amber-400">
                    {{ $chapterStats['parent_missing_meta'] ?? 0 }}
                </div>
            </div>
            <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
                <div class="text-xs text-gray-500 dark:text-gray-400">Parent story not imported yet</div>
                <div class="mt-1 text-xl font-semibold text-rose-600 dark:text-rose-400">
                    {{ $chapterStats['parent_not_imported_locally'] ?? 0 }}
                </div>
            </div>
        </div>

        @if ($hasOrphan)
            <div class="rounded-lg border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-950/50 p-4 text-sm text-amber-800 dark:text-amber-200">
                <strong>Heads up:</strong> Some chapters will arrive without a parent story link. They'll still import (story_id null), and you can assign the story manually from each chapter's edit page later.
                <ul class="mt-2 list-disc list-inside text-xs space-y-1">
                    <li><em>"Parent meta missing"</em> means the WP REST API didn't return fictioneer_chapter_story. Install/upgrade the Moonlight Court companion plugin (v1.1.0+) on WP, then re-run this import.</li>
                    <li><em>"Parent story not imported yet"</em> means the WP story exists but you haven't imported it locally. Run a Stories import first, then re-run this Chapters import.</li>
                </ul>
            </div>
        @endif
    @endif

    @if (empty($previews))
        <div class="rounded-lg border border-dashed border-gray-300 dark:border-gray-700 p-6 text-center">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                No chapters would be imported. They may all already exist locally, or the source returned no items.
            </p>
        </div>
    @else
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">WP&nbsp;ID</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Title</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Status</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Publish</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Parent story</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Group</th>
                        <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Chars</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700 bg-white dark:bg-gray-900">
                    @foreach ($previews as $row)
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800">
                            <td class="px-3 py-2 align-top text-gray-700 dark:text-gray-300 whitespace-nowrap">#{{ $row['wp_id'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-900 dark:text-gray-100 font-medium">{{ $row['title'] }}</td>
                            <td class="px-3 py-2 align-top">
                                <span class="inline-flex items-center rounded-md bg-gray-100 dark:bg-gray-800 px-2 py-1 text-xs font-medium text-gray-700 dark:text-gray-300">
                                    {{ ucwords($row['status']) }}
                                </span>
                            </td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 whitespace-nowrap text-xs">{{ $row['publish_date'] ?? '—' }}</td>
                            <td class="px-3 py-2 align-top text-xs">
                                @if ($row['parent_local_id'])
                                    <span class="inline-flex items-center rounded-full bg-emerald-100 dark:bg-emerald-950/50 px-2 py-0.5 font-medium text-emerald-700 dark:text-emerald-300">
                                        Story #{{ $row['parent_local_id'] }}
                                    </span>
                                @elseif ($row['parent_wp_id'])
                                    <span class="inline-flex items-center rounded-full bg-rose-100 dark:bg-rose-950/50 px-2 py-0.5 font-medium text-rose-700 dark:text-rose-300">
                                        WP&nbsp;#{{ $row['parent_wp_id'] }} (not local)
                                    </span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-amber-100 dark:bg-amber-950/50 px-2 py-0.5 font-medium text-amber-700 dark:text-amber-300">
                                        no meta
                                    </span>
                                @endif
                                @if (! empty($row['parent_reason']))
                                    <div class="mt-1 text-[10px] text-gray-500 dark:text-gray-400">{{ $row['parent_reason'] }}</div>
                                @endif
                            </td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 text-xs">{{ $row['group'] ?: '—' }}</td>
                            <td class="px-3 py-2 align-top text-right text-gray-500 dark:text-gray-400 text-xs">{{ number_format($row['content_chars'] ?? 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (! empty($errors))
        <div class="rounded-lg border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-950/50 p-4">
            <p class="text-sm font-medium text-amber-800 dark:text-amber-200 mb-2">
                Some chapters could not be fully processed:
            </p>
            <ul class="list-disc list-inside space-y-1 text-xs text-amber-700 dark:text-amber-300">
                @foreach (array_slice($errors, 0, 10) as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
