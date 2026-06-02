@php
    /** @var array $result */
    $previews = $result['previews'] ?? [];
    $unmatched = $result['unmatched_prefixes'] ?? [];
@endphp

<div class="space-y-4">
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
        <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
            <div class="text-xs text-gray-500 dark:text-gray-400">By configured prefix</div>
            <div class="mt-1 text-xl font-semibold text-emerald-600 dark:text-emerald-400">
                {{ $result['matched_by']['chapter_prefix'] ?? 0 }}
            </div>
        </div>
        <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
            <div class="text-xs text-gray-500 dark:text-gray-400">By short_code</div>
            <div class="mt-1 text-xl font-semibold text-emerald-600 dark:text-emerald-400">
                {{ $result['matched_by']['short_code'] ?? 0 }}
            </div>
        </div>
        <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
            <div class="text-xs text-gray-500 dark:text-gray-400">By title acronym</div>
            <div class="mt-1 text-xl font-semibold text-emerald-600 dark:text-emerald-400">
                {{ $result['matched_by']['acronym'] ?? 0 }}
            </div>
        </div>
        <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
            <div class="text-xs text-gray-500 dark:text-gray-400">Still unmatched</div>
            <div class="mt-1 text-xl font-semibold text-rose-600 dark:text-rose-400">
                {{ $result['unmatched'] ?? 0 }}
            </div>
        </div>
    </div>

    @if (! empty($unmatched))
        <div class="rounded-lg border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-950/50 p-4">
            <p class="text-sm font-medium text-amber-800 dark:text-amber-200 mb-2">
                Unmatched prefixes — set "Chapter title prefix" on the matching Story to link these.
            </p>
            <div class="grid grid-cols-2 md:grid-cols-3 gap-2 text-xs">
                @foreach ($unmatched as $prefix => $count)
                    <div class="flex items-center justify-between rounded border border-amber-200 dark:border-amber-800 bg-white dark:bg-gray-900 px-2 py-1.5">
                        <code class="font-mono font-semibold text-amber-900 dark:text-amber-200">{{ $prefix }}</code>
                        <span class="text-amber-700 dark:text-amber-300">{{ $count }} chapter{{ $count === 1 ? '' : 's' }}</span>
                    </div>
                @endforeach
            </div>
            <p class="text-xs text-amber-700 dark:text-amber-300 mt-3">
                Open <a href="{{ route('filament.admin.resources.stories.index') }}" class="underline font-medium">Stories</a>,
                edit each story, and put the prefix from the list above into its "Chapter title prefix" field.
                Then run this linker again.
            </p>
        </div>
    @endif

    @if (! empty($previews))
        <div>
            <p class="text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                Preview (first {{ count($previews) }} of {{ $result['matched'] }} matches):
            </p>
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                    <thead class="bg-gray-50 dark:bg-gray-800">
                        <tr>
                            <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Chapter</th>
                            <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Prefix</th>
                            <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">→ Story</th>
                            <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Strategy</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700 bg-white dark:bg-gray-900">
                        @foreach ($previews as $row)
                            <tr class="hover:bg-gray-50 dark:hover:bg-gray-800">
                                <td class="px-3 py-2 text-gray-900 dark:text-gray-100">{{ \Illuminate\Support\Str::limit($row['title'], 50) }}</td>
                                <td class="px-3 py-2"><code class="font-mono text-xs">{{ $row['prefix'] }}</code></td>
                                <td class="px-3 py-2 text-gray-700 dark:text-gray-300">
                                    #{{ $row['story_id'] }} {{ \Illuminate\Support\Str::limit($row['story_title'] ?? '', 30) }}
                                </td>
                                <td class="px-3 py-2">
                                    <span @class([
                                        'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium',
                                        'bg-emerald-100 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300' => $row['strategy'] === 'chapter_prefix',
                                        'bg-sky-100 dark:bg-sky-950/50 text-sky-700 dark:text-sky-300'              => $row['strategy'] === 'short_code',
                                        'bg-violet-100 dark:bg-violet-950/50 text-violet-700 dark:text-violet-300'  => $row['strategy'] === 'acronym',
                                    ])>
                                        {{ $row['strategy'] }}
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
