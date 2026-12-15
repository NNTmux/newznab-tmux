@extends('forum.layout', ['title' => __('Manage categories')])

@section('discussion')
    <div class="grid items-start gap-5 xl:grid-cols-2">
        <x-panel padding="sm" class="divide-y divide-line">
            @forelse ($categories as $category)
                <div id="category-{{ $category->id }}" class="flex items-center gap-2 py-3">
                    <a href="{{ $category->url() }}" class="min-w-0 flex-1 break-words font-semibold text-link">{{ str_repeat('— ', $category->depth) }}{{ $category->title }}</a>
                    <form method="POST" action="{{ route('forum.bulk.category.reorder') }}" class="flex" @submit="reorder">
                        @csrf
                        <input type="hidden" name="id" value="{{ $category->id }}">
                        <x-icon-button type="submit" name="direction" value="up" icon="fa-solid fa-arrow-up" :label="__('Move :name up', ['name' => $category->title])" />
                        <x-icon-button type="submit" name="direction" value="down" icon="fa-solid fa-arrow-down" :label="__('Move :name down', ['name' => $category->title])" />
                    </form>
                    <x-button variant="secondary" size="sm" :href="route('forum.category.manage', ['edit' => $category->id]).'#category-form'">{{ __('Edit') }}</x-button>
                </div>
            @empty
                <p class="p-4 text-fg-muted">{{ __('Create a category to get started.') }}</p>
            @endforelse
        </x-panel>
        <x-panel id="category-form" class="space-y-5">
            <h2 class="text-xl font-bold">{{ $editing->exists ? __('Edit category') : __('New category') }}</h2>
            <form method="POST" action="{{ $editing->exists ? $editing->url('category.update') : route('forum.category.store') }}" class="space-y-4">
                @csrf
                @if ($editing->exists)
                    @method('PATCH')
                @endif
                <x-field for="title" name="title" :label="__('Name')" required>
                    <x-input name="title" id="title" required maxlength="255" :value="old('title', $editing->title)" />
                </x-field>
                <x-field for="description" name="description" :label="__('Description')">
                    <x-textarea name="description" id="description" rows="2" maxlength="255">{{ old('description', $editing->description) }}</x-textarea>
                </x-field>
                <x-field for="parent_id" name="parent_id" :label="__('Parent category')">
                    <x-select name="parent_id" id="parent_id">
                        <option value="">{{ __('Top level') }}</option>
                        @foreach ($categories as $option)
                            @continue($editing->exists && ($editing->is($option) || $option->isDescendantOf($editing)))
                            <option value="{{ $option->id }}" @selected(old('parent_id', $editing->parent_id) == $option->id)>{{ str_repeat('— ', $option->depth) }}{{ $option->title }}</option>
                        @endforeach
                    </x-select>
                </x-field>
                <div class="flex gap-5">
                    @foreach (['color_light_mode' => __('Light color'), 'color_dark_mode' => __('Dark color')] as $key => $label)
                        <x-field :for="$key" :name="$key" :label="$label">
                            <input type="color" name="{{ $key }}" id="{{ $key }}" value="{{ old($key, $editing->$key ?? '#007bff') }}" class="h-10 w-20 cursor-pointer rounded-control">
                        </x-field>
                    @endforeach
                </div>
                @foreach (['accepts_threads' => __('Accept new discussions'), 'is_private' => __('Private (visible to all members)'), 'thread_approval_enabled' => __('Review new discussions'), 'post_approval_enabled' => __('Review replies')] as $key => $label)
                    <label class="flex items-center gap-2 text-sm">
                        <input type="hidden" name="{{ $key }}" value="0">
                        <input type="checkbox" name="{{ $key }}" value="1" @checked(old($key, $editing->$key ?? $key === 'accepts_threads')) class="rounded-control text-accent">
                        {{ $label }}
                    </label>
                @endforeach
                <x-button type="submit">{{ __('Save category') }}</x-button>
                @if ($editing->exists)
                    <x-button variant="ghost" :href="route('forum.category.manage')">{{ __('Cancel') }}</x-button>
                @endif
            </form>
            @if ($editing->exists)
                <form method="POST" action="{{ $editing->url('category.delete') }}" class="space-y-3 border-t border-line pt-4" data-confirm="{{ __('Permanently delete this category, all subcategories and their discussions?') }}">
                    @csrf @method('DELETE')
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" name="confirm" value="1" required class="rounded-control text-accent">
                        {{ __('Permanently remove this category and all of its contents') }}
                    </label>
                    <x-button type="submit" variant="danger" size="sm">{{ __('Delete category') }}</x-button>
                </form>
            @endif
        </x-panel>
    </div>
@endsection
