@inject('formatter', 'App\Services\Forum\ForumContent')
@php
    $html = old('format', $editing?->content_format) === 'html';
    $draft = old('content', $editing?->content ?? '');
    $draft = is_string($draft) ? $draft : '';
    $value = $html ? $formatter->clean($draft) : $draft;
@endphp
<form method="POST" action="{{ $target }}" class="space-y-4">
    @csrf
    @if ($editing)
        @method('PATCH')
    @elseif ($quote)
        <input type="hidden" name="post" value="{{ $quote->id }}">
    @elseif (!isset($thread))
        <x-field name="title" for="title" :label="__('Title')" required>
            <x-input name="title" id="title" :value="old('title')" required minlength="3" maxlength="255" />
        </x-field>
    @endif
    <div x-data="tinyMceEditor">
        <input type="hidden" name="format" value="{{ $html ? 'html' : 'plain' }}">
        <x-field name="content" for="forum-message" :label="__('Message')" required>
            <x-textarea id="forum-message" name="content" rows="10" class="tinymce-editor" data-forum-editor data-tinymce-api-key="{{ config('tinymce.api_key') }}" :data-format="$html ? 'html' : 'plain'">{{ $value }}</x-textarea>
        </x-field>
    </div>
    <x-button type="submit" icon="fa-solid fa-paper-plane">{{ $editing ? __('Save changes') : (isset($thread) ? __('Post reply') : __('Start discussion')) }}</x-button>
</form>
