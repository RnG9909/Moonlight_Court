<x-filament-panels::page>
    <form wire:submit="runFullMigration">
        {{ $this->form }}

        <div class="mt-6 flex justify-end gap-x-2">
            @foreach ($this->getFormActions() as $action)
                {{ $action }}
            @endforeach
        </div>
    </form>

    @if (! empty($runResults))
        <div class="mt-8 space-y-4">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Last migration run</h2>

            <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
                @foreach ($runResults as $resource => $r)
                    @php
                        $imported = $r['imported'] ?? 0;
                        $skipped = $r['skipped'] ?? 0;
                        $failed = $r['failed'] ?? 0;
                        $errors = $r['errors'] ?? [];
                        $accent = $failed > 0 || ! empty($errors) ? 'amber' : 'emerald';
                    @endphp
                    <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-4">
                        <div class="text-sm font-medium text-gray-700 dark:text-gray-300 uppercase tracking-wide">
                            {{ $resource }}
                        </div>
                        <div class="mt-2 text-2xl font-bold text-{{ $accent }}-600 dark:text-{{ $accent }}-400">
                            {{ $imported }}
                        </div>
                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            imported
                        </div>
                        <div class="mt-3 grid grid-cols-2 gap-2 text-xs">
                            <div class="rounded bg-gray-100 dark:bg-gray-800 px-2 py-1">
                                <div class="text-gray-500 dark:text-gray-400">Skipped</div>
                                <div class="font-semibold text-gray-700 dark:text-gray-300">{{ $skipped }}</div>
                            </div>
                            <div class="rounded bg-gray-100 dark:bg-gray-800 px-2 py-1">
                                <div class="text-gray-500 dark:text-gray-400">Failed</div>
                                <div class="font-semibold text-{{ $failed > 0 ? 'rose' : 'gray' }}-600 dark:text-{{ $failed > 0 ? 'rose' : 'gray' }}-400">
                                    {{ $failed }}
                                </div>
                            </div>
                        </div>

                        @if ($resource === 'chapters' && isset($r['chapter_stats']))
                            @php $cs = $r['chapter_stats']; @endphp
                            <div class="mt-3 pt-3 border-t border-gray-200 dark:border-gray-700 space-y-1 text-xs text-gray-600 dark:text-gray-400">
                                <div>Parent linked: <span class="font-medium text-gray-900 dark:text-gray-100">{{ $cs['parent_linked'] ?? 0 }}</span></div>
                                @if (! empty($cs['linker_matched']))
                                    <div>Linker matched: <span class="font-medium text-emerald-600 dark:text-emerald-400">{{ $cs['linker_matched'] }}</span></div>
                                @endif
                                @if (! empty($cs['orphan_relinked']))
                                    <div>Orphans re-linked: <span class="font-medium text-emerald-600 dark:text-emerald-400">{{ $cs['orphan_relinked'] }}</span></div>
                                @endif
                                <div>Categories assigned: <span class="font-medium text-gray-900 dark:text-gray-100">{{ $cs['categories_assigned'] ?? 0 }}</span></div>
                                <div>short_code rewrites: <span class="font-medium text-gray-900 dark:text-gray-100">{{ $cs['short_codes_normalised'] ?? 0 }}</span></div>
                                @if (! empty($cs['parent_missing_meta']))
                                    <div class="text-amber-600 dark:text-amber-400">Meta missing: {{ $cs['parent_missing_meta'] }} (install plugin v1.1.0+)</div>
                                @endif
                            </div>
                        @endif

                        @if (! empty($errors))
                            <details class="mt-3 text-xs">
                                <summary class="cursor-pointer text-amber-700 dark:text-amber-400 font-medium">
                                    {{ count($errors) }} error(s) — click to expand
                                </summary>
                                <ul class="mt-2 space-y-1 list-disc list-inside text-amber-600 dark:text-amber-300">
                                    @foreach (array_slice($errors, 0, 10) as $err)
                                        <li>{{ \Illuminate\Support\Str::limit($err, 200) }}</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</x-filament-panels::page>
