@php
    $allRuns = $runs ?? collect();
    $previousRuns = $allRuns->skip(1)->values();
@endphp

@if ($previousRuns->isNotEmpty())
    <div class="mt-4 rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-[#1e1f20] p-4 space-y-3">
        <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Run History</h4>

        <ul class="space-y-2">
            @foreach ($previousRuns as $run)
                @php
                    $preview = $run->final_response ?? $run->draft_response;
                    $stepCount = $run->steps->count();
                @endphp
                <li x-data="{ open: false }" class="rounded-xl border border-gray-200 dark:border-gray-800 bg-gray-50 dark:bg-[#141414] overflow-hidden">
                    <button
                        type="button"
                        @click="open = !open"
                        :aria-expanded="open ? 'true' : 'false'"
                        class="w-full px-3 py-2 flex items-center justify-between text-left hover:bg-gray-100 dark:hover:bg-[#1a1b1e] transition-colors"
                    >
                        <span class="min-w-0 flex-1">
                            <span class="flex items-center gap-2 text-xs">
                                <span class="font-mono text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Str::limit($run->run_uuid ?? '', 8) }}</span>
                                <span class="text-gray-400 dark:text-gray-500">{{ $run->created_at?->format('Y-m-d H:i') }}</span>
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-gray-200 dark:bg-gray-800 text-gray-700 dark:text-gray-300">{{ $run->current_state }}</span>
                            </span>
                            @if ($preview)
                                <span class="block text-[11px] text-gray-500 dark:text-gray-400 truncate mt-0.5">{{ $preview }}</span>
                            @endif
                            @if ($run->error_message)
                                <span class="block text-[11px] text-rose-600 dark:text-rose-400 truncate mt-0.5">{{ $run->error_message }}</span>
                            @endif
                            <span class="block text-[10px] text-gray-400 dark:text-gray-500 mt-0.5">{{ $stepCount }} steps</span>
                        </span>
                        <svg class="w-4 h-4 transition-transform duration-200 flex-shrink-0 ml-1" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                        </svg>
                    </button>

                    <div x-show="open" x-collapse class="px-3 pb-3 pt-1 border-t border-gray-200/60 dark:border-gray-800/60 space-y-2">
                        @if ($stepCount === 0)
                            <p class="text-[11px] text-gray-400 dark:text-gray-500 italic">No execution steps recorded.</p>
                        @else
                            <ol class="space-y-1.5">
                                @foreach ($run->steps as $step)
                                    @php
                                        $output = is_array($step->output) ? $step->output : [];
                                        $summary = null;
                                        if (isset($output['outcome'])) {
                                            $summary = 'Outcome: '.$output['outcome'];
                                        } elseif (isset($output['status'])) {
                                            $summary = 'Status: '.$output['status'];
                                        } elseif (isset($output['is_fallback'])) {
                                            $summary = $output['is_fallback'] ? 'Fallback: sources only' : 'No fallback';
                                        } elseif (isset($output['sufficient'])) {
                                            $summary = $output['sufficient'] ? 'Sufficient information' : 'Missing information';
                                        }
                                    @endphp
                                    <li class="flex items-start gap-2 text-[11px]">
                                        <span class="mt-0.5 inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium
                                            @if ($step->step_type === 'agent') bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300
                                            @elseif ($step->step_type === 'tool') bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300
                                            @else bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300
                                            @endif">
                                            {{ $step->step_type }}
                                        </span>
                                        <div class="flex-1 min-w-0">
                                            <div class="font-medium text-gray-800 dark:text-gray-200">{{ $step->name }}</div>
                                            <div class="text-gray-400 dark:text-gray-500">Status: {{ $step->status ?? '—' }}</div>
                                            @if ($step->error_message)
                                                <div class="text-rose-600 dark:text-rose-400">Error: {{ $step->error_message }}</div>
                                            @endif
                                            @if ($summary)
                                                <div class="text-gray-500 dark:text-gray-400">{{ $summary }}</div>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </div>
@endif