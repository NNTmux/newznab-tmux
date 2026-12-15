<form action="{{ route('forum.bulk', $kind) }}" method="POST" id="forum-bulk" class="flex flex-wrap items-center gap-3">
    @csrf
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" @change="selectAll" class="rounded-control text-accent"> {{ __('Select all') }}</label>
    <div class="max-w-full">
        <x-select class="pe-10" name="action" required aria-label="{{ __('Moderation action') }}" @change="choose">
            <option value="">{{ $kind === 'thread' ? __('Moderate discussions') : __('Moderate replies') }}</option>
            @if (!($trash ?? false))
                @if ($kind === 'thread')
                    @foreach (['pin','unpin','lock','unlock','move'] as $action)
                        <option value="{{ $action }}">{{ __(ucfirst($action)) }}</option>
                    @endforeach
                @endif
                <option value="approve">{{ __('Approve') }}</option>
                <option value="unapprove">{{ __('Return to pending') }}</option>
                <option value="delete">{{ __('Delete') }}</option>
            @endif
            @if (($trash ?? false) || $kind === 'post')
                <option value="restore">{{ __('Restore') }}</option>
                <option value="purge">{{ __('Permanently delete trashed items') }}</option>
            @endif
        </x-select>
    </div>
    @if ($kind === 'thread' && !($trash ?? false))
        <div x-show="moving" x-cloak>
            <x-select class="pe-10" name="destination" aria-label="{{ __('Move to category') }}">
                <option value="">{{ __('Choose destination') }}</option>
                @foreach ($destinations as $destination)
                    <option value="{{ $destination->id }}">{{ $destination->title }}</option>
                @endforeach
            </x-select>
        </div>
    @endif
    <label x-show="purging" x-cloak class="text-sm"><input type="checkbox" name="confirm" value="1"> {{ __('I understand this is permanent') }}</label>
    <x-button type="submit" variant="secondary" size="sm">{{ __('Apply') }}</x-button>
</form>
