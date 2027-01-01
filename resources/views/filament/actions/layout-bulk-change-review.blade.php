@php
    use Capell\LayoutBuilder\Models\LayoutBulkChangeRun;
    use Capell\LayoutBuilder\Support\LayoutBulkChangeReview;

    /** @var LayoutBulkChangeRun|null $run */
    $summary = $run?->summary ?? [];
    $rows = $run instanceof LayoutBulkChangeRun ? LayoutBulkChangeReview::rows($run) : [];
@endphp

@if (! $run instanceof LayoutBulkChangeRun)
    <div class="text-sm text-gray-600 dark:text-gray-300">
        {{ __('capell-layout-builder::message.bulk_change_preview_missing') }}
    </div>
@else
    <div class="space-y-5">
        <dl class="grid grid-cols-2 gap-3 md:grid-cols-6">
            @foreach ([
                          'target_layouts' => __('capell-layout-builder::generic.layouts'),
                          'target_pages' => __('capell-layout-builder::generic.pages'),
                          'changed_layouts' => __('capell-layout-builder::generic.changed'),
                          'blocked_layouts' => __('capell-layout-builder::generic.blocked'),
                          'skipped_layouts' => __('capell-layout-builder::generic.skipped'),
                      ] as $key => $label)
                <div>
                    <dt
                        class="text-xs font-medium text-gray-500 dark:text-gray-400"
                    >
                        {{ $label }}
                    </dt>
                    <dd
                        class="text-lg font-semibold text-gray-950 dark:text-white"
                    >
                        {{ $summary[$key] ?? 0 }}
                    </dd>
                </div>
            @endforeach

            <div>
                <dt
                    class="text-xs font-medium text-gray-500 dark:text-gray-400"
                >
                    {{ __('capell-layout-builder::generic.status') }}
                </dt>
                <dd class="text-lg font-semibold text-gray-950 dark:text-white">
                    {{ $run->status->getLabel() }}
                </dd>
            </div>
        </dl>

        <div
            class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10"
        >
            <table
                class="min-w-full divide-y divide-gray-200 text-sm dark:divide-white/10"
            >
                <thead class="bg-gray-50 dark:bg-white/5">
                    <tr>
                        <th
                            class="px-3 py-2 text-left font-semibold text-gray-950 dark:text-white"
                        >
                            {{ __('capell-layout-builder::generic.layout') }}
                        </th>
                        <th
                            class="px-3 py-2 text-left font-semibold text-gray-950 dark:text-white"
                        >
                            {{ __('capell-layout-builder::generic.notes') }}
                        </th>
                        <th
                            class="px-3 py-2 text-left font-semibold text-gray-950 dark:text-white"
                        >
                            {{ __('capell-layout-builder::generic.status') }}
                        </th>
                        <th
                            class="px-3 py-2 text-left font-semibold text-gray-950 dark:text-white"
                        >
                            {{ __('capell-layout-builder::generic.before') }}
                        </th>
                        <th
                            class="px-3 py-2 text-left font-semibold text-gray-950 dark:text-white"
                        >
                            {{ __('capell-layout-builder::generic.after') }}
                        </th>
                        <th
                            class="px-3 py-2 text-left font-semibold text-gray-950 dark:text-white"
                        >
                            {{ __('capell-layout-builder::generic.pages') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    {{-- The sentences are what a person has to read, so they stand beside the layout and stay wide enough on a phone. --}}
                    @foreach ($rows as $row)
                        <tr>
                            <td
                                class="px-3 py-3 align-top text-gray-950 dark:text-white"
                            >
                                <div class="font-medium">
                                    {{ $row['layout'] ?? __('capell-layout-builder::generic.unknown') }}
                                </div>
                                <div
                                    class="text-xs text-gray-500 dark:text-gray-400"
                                >
                                    {{ $row['key'] }}
                                </div>
                            </td>
                            <td
                                style="min-width: 13rem"
                                class="px-3 py-3 align-top text-gray-700 dark:text-gray-300"
                            >
                                @foreach ($row['notes'] as $note)
                                    <div>{{ $note }}</div>
                                @endforeach

                                @foreach ($row['warnings'] as $warning)
                                    <div
                                        class="text-danger-600 dark:text-danger-400 font-medium"
                                    >
                                        {{ $warning }}
                                    </div>
                                @endforeach

                                @if ($row['isReady'])
                                    <div>
                                        {{ __('capell-layout-builder::message.bulk_change_ready_to_apply') }}
                                    </div>
                                @endif
                            </td>
                            <td
                                class="px-3 py-3 align-top text-gray-700 dark:text-gray-300"
                            >
                                {{ $row['status'] }}
                            </td>
                            <td
                                class="max-w-xs px-3 py-3 align-top text-gray-700 dark:text-gray-300"
                            >
                                @foreach ($row['before'] as $line)
                                    <div>{{ $line }}</div>
                                @endforeach
                            </td>
                            <td
                                class="max-w-xs px-3 py-3 align-top text-gray-700 dark:text-gray-300"
                            >
                                @foreach ($row['after'] as $line)
                                    <div>{{ $line }}</div>
                                @endforeach
                            </td>
                            <td
                                class="px-3 py-3 align-top text-gray-700 dark:text-gray-300"
                            >
                                {{ $row['pages'] }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
