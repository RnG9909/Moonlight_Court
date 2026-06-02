@php
    /** @var array $previews */
    /** @var array $errors */
    /** @var bool  $authenticated */
    /** @var array $roleStats */
@endphp

<div class="space-y-4">
    @if (! $authenticated)
        <div class="rounded-lg border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-950/50 p-4">
            <p class="text-sm font-medium text-amber-800 dark:text-amber-200">
                You ran this anonymously.
            </p>
            <p class="text-xs text-amber-700 dark:text-amber-300 mt-1">
                The WordPress API only returns public profile data without authentication —
                emails become placeholders like <code>slug@host</code>, usernames may be missing, and roles are hidden.
                Welcome emails are not sent to placeholder addresses.
                Provide a WP admin username + Application Password to get real data.
            </p>
        </div>
    @endif

    @if (! empty($roleStats))
        <div class="grid grid-cols-2 md:grid-cols-3 gap-3">
            @php
                $cards = [
                    ['label' => 'Roles created',      'value' => $roleStats['roles_created']      ?? 0, 'color' => 'violet'],
                    ['label' => 'Role assignments',   'value' => $roleStats['role_assignments']   ?? 0, 'color' => 'emerald'],
                    ['label' => 'Permissions synced', 'value' => $roleStats['permissions_synced'] ?? 0, 'color' => 'cyan'],
                ];
            @endphp
            @foreach ($cards as $c)
                <div class="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 p-3">
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $c['label'] }}</div>
                    <div class="mt-1 text-xl font-semibold text-{{ $c['color'] }}-600 dark:text-{{ $c['color'] }}-400">{{ $c['value'] }}</div>
                </div>
            @endforeach
        </div>
    @endif

    @if (empty($previews))
        <div class="rounded-lg border border-dashed border-gray-300 dark:border-gray-700 p-6 text-center">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                No users to preview. They may all already exist locally, or the source returned no items.
            </p>
        </div>
    @else
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">WP&nbsp;ID</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Name</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Username</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Email</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">WP Roles</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">→ Local Roles</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400 uppercase text-xs">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700 bg-white dark:bg-gray-900">
                    @foreach ($previews as $row)
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800">
                            <td class="px-3 py-2 align-top text-gray-700 dark:text-gray-300 whitespace-nowrap">#{{ $row['wp_id'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-900 dark:text-gray-100 font-medium">{{ $row['name'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 text-xs font-mono">{{ $row['username'] ?? '—' }}</td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 text-xs">{{ $row['email'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 text-xs">
                                @if (! empty($row['roles']))
                                    @foreach ($row['roles'] as $r)
                                        <span class="inline-flex items-center rounded-md bg-gray-100 dark:bg-gray-800 px-2 py-0.5 text-xs text-gray-700 dark:text-gray-300 mr-1">{{ $r }}</span>
                                    @endforeach
                                @else
                                    <span class="text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 align-top text-gray-500 dark:text-gray-400 text-xs">
                                @if (! empty($row['local_roles']))
                                    @foreach ($row['local_roles'] as $r)
                                        <span class="inline-flex items-center rounded-md bg-violet-100 dark:bg-violet-950/50 px-2 py-0.5 text-xs font-medium text-violet-700 dark:text-violet-300 mr-1">{{ $r }}</span>
                                    @endforeach
                                @else
                                    <span class="text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 align-top">
                                @if ($row['would'] === 'create')
                                    <span class="inline-flex items-center rounded-md bg-emerald-100 dark:bg-emerald-950/50 px-2 py-0.5 text-xs font-medium text-emerald-700 dark:text-emerald-300">Create</span>
                                @else
                                    <span class="inline-flex items-center rounded-md bg-gray-100 dark:bg-gray-800 px-2 py-0.5 text-xs text-gray-600 dark:text-gray-400">{{ $row['would'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (! empty($errors))
        <div class="rounded-lg border border-rose-300 dark:border-rose-700 bg-rose-50 dark:bg-rose-950/50 p-4">
            <p class="text-sm font-medium text-rose-800 dark:text-rose-200 mb-2">Errors:</p>
            <ul class="list-disc list-inside space-y-1 text-xs text-rose-700 dark:text-rose-300">
                @foreach (array_slice($errors, 0, 10) as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
