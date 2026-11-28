<div class="flex-1 flex items-center justify-center p-6 sm:p-6 overflow-y-auto">
    <div class="w-full max-w-lg space-y-6">
        <div>
            <h1 class="text-xl font-semibold" style="color: var(--text-primary);">Upload Regulatory Documents</h1>
            <p class="text-sm mt-1" style="color: var(--text-secondary);">Upload one or more PDF or DOCX files (up to {{ \App\Livewire\DocumentUpload::MAX_FILES ?? 10 }}). Each document will be processed and queued for review.</p>
        </div>

        @if ($feedback !== '')
            <x-alert :type="$feedbackType">{{ $feedback }}</x-alert>
        @endif

        @if (count($results) > 0)
            <x-card>
                <div class="space-y-2">
                    <h2 class="text-sm font-semibold" style="color: var(--text-primary);">Upload results</h2>
                    <ul class="space-y-2">
                        @foreach ($results as $result)
                            <li class="flex items-start gap-2 text-sm">
                                @if ($result['type'] === 'success')
                                    <span class="mt-1 h-2 w-2 rounded-full flex-shrink-0" style="background-color: var(--success);"></span>
                                    <span style="color: var(--text-primary);"><span class="font-medium">{{ $result['name'] }}</span> — {{ $result['message'] }}</span>
                                @elseif ($result['type'] === 'duplicate')
                                    <span class="mt-1 h-2 w-2 rounded-full flex-shrink-0" style="background-color: var(--warning);"></span>
                                    <span style="color: var(--text-primary);"><span class="font-medium">{{ $result['name'] }}</span> — {{ $result['message'] }}</span>
                                @else
                                    <span class="mt-1 h-2 w-2 rounded-full flex-shrink-0" style="background-color: var(--error);"></span>
                                    <span style="color: var(--text-primary);"><span class="font-medium">{{ $result['name'] }}</span> — {{ $result['message'] }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </x-card>
        @endif

        <x-card>
            <div class="space-y-4">
                <div>
                    <label class="block text-sm font-medium mb-2" style="color: var(--text-primary);">Document files</label>
                    <input
                        type="file"
                        multiple
                        wire:model="files"
                        accept=".pdf,.docx"
                        class="block w-full text-sm rounded-lg border p-2"
                        style="background-color: var(--bg-secondary); border-color: var(--border-primary); color: var(--text-primary);"
                    >
                    @error('files')
                        <p class="text-sm mt-1" style="color: var(--error);">{{ $message }}</p>
                    @enderror
                    @error('files.*')
                        <p class="text-sm mt-1" style="color: var(--error);">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex items-center gap-3">
                    <x-button
                        wire:click="submitUpload"
                        wire:loading.attr="disabled"
                        wire:target="submitUpload"
                        :disabled="count($files ?? []) === 0"
                    >
                        <span wire:loading.remove wire:target="submitUpload">Upload</span>
                        <span wire:loading wire:target="submitUpload" class="">
                            <svg class="animate-spin h-4 w-4 inline" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                            </svg>
                            <span>Uploading...</span>
                        </span>
                    </x-button>
                    <span class="text-xs" style="color: var(--text-secondary);">PDF or DOCX &middot; up to {{ round(config('documents.max_upload_kb') / 1024, 1) }} MB each</span>
                </div>
            </div>
        </x-card>
    </div>
</div>
