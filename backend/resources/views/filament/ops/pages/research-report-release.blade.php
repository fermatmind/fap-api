<x-filament-panels::page>
    <form wire:submit="saveDraft" class="space-y-4">
        <label for="research-report-package-file">{{ __('ops.research_release.file') }}</label>
        <input id="research-report-package-file" type="file" accept=".json,application/json" wire:model="packageFile" />
        @error('packageFile') <p role="alert" class="text-danger-600">{{ $message }}</p> @enderror
        <label for="research-report-package">{{ __('ops.research_release.package') }}</label>
        <textarea id="research-report-package" wire:model="packageJson" rows="12"
            class="block w-full rounded-lg border-gray-400 font-mono text-sm dark:bg-gray-900"></textarea>
        @error('packageJson') <p role="alert" class="text-danger-600">{{ $message }}</p> @enderror
        <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="packageFile,saveDraft">{{ __('ops.research_release.draft') }}</x-filament::button>
    </form>

    @if ($draftTitles !== [])
        <p><code>{{ $draftPackageHash }}</code></p>
        <ul>
            @foreach ($draftTitles as $draft)
                <li>{{ $draft['locale'] }} · {{ $draft['title'] }}</li>
            @endforeach
        </ul>
        @if ($published)
            <p role="status">{{ __('ops.research_release.published') }}</p>
        @else
            <x-filament::button wire:click="publish">{{ __('ops.research_release.publish') }}</x-filament::button>
        @endif
    @endif
</x-filament-panels::page>
