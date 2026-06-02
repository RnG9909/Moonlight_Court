@php
    /** @var array $previews */
    /** @var array $errors */
    /** @var array $taxonomyStats */
@endphp

<div class="space-y-4">
    @if (! empty($taxonomyStats))
        <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
            @php
                $stats = [
                    ['label' => 'Categories created',       'value' => $taxonomyStats['categories_created']       ?? 0, 'color' => 'blue'],
                    ['label' => 'Genres created',           'value' => $taxonomyStats['genres_created']           ?? 0, 'color' => 'violet'],
                    ['label' => 'Tags created',             'value' => $taxonomyStats['tags_created']             ?? 0, 'color' => 'emerald'],
                    ['label' => 'Terms resolved',           'value' => $taxonomyStats['terms_resolved']           ?? 0, 'color' => 'gray'],
                    ['label' => 'Covers downloaded',        'value' => $taxonomyStats['covers_downloaded']        ?? 0, 'color' => 'fuchsia'],
                    ['label' => 'Covers reused (existing)', 'value' => $taxonomyStats['covers_skipped_existing']  ?? 0, 'color' => 'cyan'],
                    ['label' => 'Covers failed',            'value' => $taxonomyStats['covers_failed']            ?? 0, 'color' => 'rose'],
                    ['label' => 'Terms failed',             'value' => $taxonomyStats['terms_failed']             ?? 0, 'color' => 'amber'],
                ];
            @endphp
            @foreach ($stats as $stat)
                <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $stat['label'] }}</div>
                    <div class="mt-1 text-xl font-semibold text-{{ $stat['color'] }}-600 dark:text-{{ $stat['color'] }}-400">
                        {{ $stat['value'] }}
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    @if (empty($previews))
        <div class="rounded-lg border border-dashed border-gray-300 dark:border-gray-700 p-6 text-center">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                No posts would be imported. They may all already exist locally, or the source returned no items.
            </p>
        </div>
    @else
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">WP&nbsp;ID</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Title</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Code</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Status</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Publish date</th>
                        <th class="px-3 py-2 text-center font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Cover</th>
                        <th class="px-3 py-2 text-center font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Cats</th>
                        <th class="px-3 py-2 text-center font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Tags</th>
                        <th class="px-3 py-2 text-center font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Genres</th>
                        <th class="px-3 py-2 text-center font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">CW</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Description preview</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700 bg-white dark:bg-gray-900">
                    @foreach ($previews as $row)
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800">
                            <td class="px-3 py-2 align-top text-gray-700 dark:text-gray-300 whitespace-nowrap">#{{ $row['wp_id'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-900 dark:text-gray-100 font-medium">{{ $row['title'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 font-mono text-xs">{{ $row['short_code'] }}</td>
                            <td class="px-3 py-2 align-top">
                                <span class="inline-flex items-center rounded-md bg-gray-100 dark:bg-gray-800 px-2 py-1 text-xs font-medium text-gray-700 dark:text-gray-300">
                                    {{ ucwords($row['status']) }}
                                </span>
                            </td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 whitespace-nowrap text-xs">{{ $row['publish_date'] ?? '—' }}</td>
                            <td class="px-3 py-2 align-top text-center">
                                @if (! empty($row['has_cover']))
                                    <span class="inline-flex items-center rounded-full bg-fuchsia-100 dark:bg-fuchsia-950/50 px-2 py-0.5 text-xs font-medium text-fuchsia-700 dark:text-fuchsia-300">Yes</span>
                                @else
                                    <span class="text-gray-400 dark:text-gray-600">—</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 align-top text-center text-gray-700 dark:text-gray-300">{{ $row['categories_count'] ?? 0 }}</td>
                            <td class="px-3 py-2 align-top text-center text-gray-700 dark:text-gray-300">{{ $row['tags_count'] ?? 0 }}</td>
                            <td class="px-3 py-2 align-top text-center text-gray-700 dark:text-gray-300">{{ $row['genres_count'] ?? 0 }}</td>
                            <td class="px-3 py-2 align-top text-center text-gray-700 dark:text-gray-300">{{ $row['content_warning_count'] ?? 0 }}</td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 text-xs">{{ $row['description_preview'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (! empty($errors))
        <div class="rounded-lg border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-950/50 p-4">
            <p class="text-sm font-medium text-amber-800 dark:text-amber-200 mb-2">
                Some posts or taxonomies could not be fully processed:
            </p>
            <ul class="list-disc list-inside space-y-1 text-xs text-amber-700 dark:text-amber-300">
                @foreach (array_slice($errors, 0, 10) as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
