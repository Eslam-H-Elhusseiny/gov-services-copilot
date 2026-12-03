@php
    $traceRun = $run ?? null;
    $steps = $traceRun?->steps ?? collect();
    $llmCalls = $traceRun?->relationLoaded('llmCalls') ? $traceRun->llmCalls : $traceRun?->llmCalls()->get() ?? collect();

    $currencies = $llmCalls->pluck('currency')->filter()->unique();
    $hasUnknownCost = $llmCalls->contains(fn ($c) => $c->cost === null);
    $canTotal = $llmCalls->isNotEmpty() && $currencies->count() === 1 && ! $hasUnknownCost;
    $totalCost = $canTotal ? round((float) $llmCalls->sum(fn ($c) => (float) $c->cost), 6) : null;
@endphp

@if ($traceRun)
    <div x-data="{ expanded: false }" class="mt-4 rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-[#1e1f20] overflow-hidden text-xs">
        <button
            type="button"
            @click="expanded = !expanded"
            :aria-expanded="expanded ? 'true' : 'false'"
            aria-controls="run-trace-body"
            class="w-full px-4 py-3 flex items-center justify-between text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-800 transition-colors"
        >
            <span class="flex items-center gap-2 font-semibold text-[11px] sm:text-xs">
                <span class="w-2 h-2 rounded-full bg-blue-500 flex-shrink-0"></span>
                <span>Execution Trace</span>
                <span class="font-mono text-gray-400 dark:text-gray-500">Run {{ \Illuminate\Support\Str::limit($traceRun->run_uuid ?? '', 8) }}</span>
                <span class="text-gray-500 dark:text-gray-400">· {{ $traceRun->current_state }}</span>
            </span>
            <svg class="w-4 h-4 transition-transform duration-200 flex-shrink-0 ml-1" :class="expanded ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
            </svg>
        </button>

        <div id="run-trace-body" x-show="expanded" x-collapse class="px-4 pb-4 pt-1 border-t border-gray-200/60 dark:border-gray-800/60 space-y-3">
            @if ($steps->isEmpty())
                <p class="text-xs text-gray-400 dark:text-gray-500 italic">No execution steps recorded.</p>
            @else
                <ol class="space-y-2">
                    @foreach ($steps as $step)
                        @php
                            $output = is_array($step->output) ? $step->output : [];
                            $summary = null;
                            if (isset($output['outcome'])) {
                                $summary = 'Outcome: '.$output['outcome'];
                                if (isset($output['reason'])) {
                                    $summary .= ' — '.$output['reason'];
                                }
                            } elseif (isset($output['status'])) {
                                $summary = 'Status: '.$output['status'];
                                if (isset($output['reason'])) {
                                    $summary .= ' — '.$output['reason'];
                                }
                            } elseif (isset($output['is_fallback'])) {
                                $summary = $output['is_fallback'] ? 'Fallback: sources only' : 'No fallback';
                            } elseif (isset($output['sufficient'])) {
                                $summary = $output['sufficient'] ? 'Sufficient information' : 'Missing information';
                        } elseif (isset($output['additional_information'])) {
                            $summary = 'Officer clarification provided';
                            }
                            if (isset($output['citations']) && is_array($output['citations'])) {
                                $summary = ($summary ? $summary.' ' : '').'('.count($output['citations']).' citations)';
                            }
                        @endphp
                        <li class="flex items-start gap-2 text-xs">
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

            @php
                $approval = $traceRun->latestApproval ?? $traceRun->approvals->first();
            @endphp

            @if ($traceRun->correlation_id)
                <div class="mt-3 text-[11px] text-gray-500 dark:text-gray-400">
                    Correlation ID: <span class="font-mono text-gray-700 dark:text-gray-300">{{ $traceRun->correlation_id }}</span>
                </div>
            @endif

            @if ($llmCalls->isNotEmpty())
                <div class="mt-3 rounded-xl border border-gray-200 dark:border-gray-800 bg-gray-50 dark:bg-[#141414] p-3 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">LLM Calls</h4>
                    <ul class="space-y-1.5">
                        @foreach ($llmCalls as $call)
                            <li class="text-[11px] text-gray-700 dark:text-gray-300 flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                <span class="font-medium">{{ $call->provider }}</span>
                                <span class="font-mono text-gray-500 dark:text-gray-400">{{ $call->model }}</span>
                                @if ($call->agent)
                                    <span class="text-gray-400 dark:text-gray-500">· {{ $call->agent }}</span>
                                @endif
                                <span class="text-gray-500 dark:text-gray-400">
                                    in {{ $call->input_tokens !== null ? number_format($call->input_tokens) : 'N/A' }}
                                    / out {{ $call->output_tokens !== null ? number_format($call->output_tokens) : 'N/A' }}
                                </span>
                                <span class="text-gray-500 dark:text-gray-400">
                                    cost {{ $call->cost !== null ? number_format((float) $call->cost, 6).' '.($call->currency ?? '') : 'N/A' }}
                                </span>
                                <span class="text-gray-500 dark:text-gray-400">{{ $call->duration_ms !== null ? $call->duration_ms.' ms' : 'N/A' }}</span>
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium
                                    @if ($call->status === 'success') bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300
                                    @elseif ($call->status === 'failed') bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300
                                    @else bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300
                                    @endif">{{ $call->status }}</span>
                            </li>
                        @endforeach
                    </ul>
                    @if ($canTotal)
                        <div class="text-[11px] font-semibold text-gray-700 dark:text-gray-300">
                            Total LLM cost: {{ number_format($totalCost, 6) }} {{ $currencies->first() }}
                        </div>
                    @elseif ($llmCalls->isNotEmpty())
                        <div class="text-[11px] text-gray-500 dark:text-gray-400">
                            Total LLM cost unavailable (incomplete or mixed-currency costs).
                        </div>
                    @endif
                </div>
            @endif

            @if ($approval)
                <div class="mt-3 rounded-xl border border-gray-200 dark:border-gray-800 bg-gray-50 dark:bg-[#141414] p-3 space-y-1">
                    <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Officer Approval</h4>
                    <div class="text-xs text-gray-700 dark:text-gray-300">
                        Decision: <span class="font-semibold">{{ $approval->decision }}</span>
                    </div>
                    @if ($approval->officer)
                        <div class="text-xs text-gray-700 dark:text-gray-300">
                            Officer: {{ $approval->officer->name }}
                        </div>
                    @endif
                    @if ($approval->created_at)
                        <div class="text-xs text-gray-500 dark:text-gray-400">
                            {{ $approval->created_at->format('Y-m-d H:i') }}
                        </div>
                    @endif
                    @if ($traceRun->current_state === 'COMPLETED')
                        <div class="text-xs font-semibold text-emerald-700 dark:text-emerald-400">
                            Official Response Submitted
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>
@endif
