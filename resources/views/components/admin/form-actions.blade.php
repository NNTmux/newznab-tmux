{{-- The form attribute links submit buttons outside the form to their original owner. --}}
@props(['cancel', 'submit' => 'Save Changes'])

<div class="admin-form-actions">
    @if($slot->isNotEmpty())
        <div class="me-auto flex flex-wrap gap-2">{{ $slot }}</div>
    @endif
    <x-admin.button :href="$cancel" tone="gray">Cancel</x-admin.button>
    <x-admin.button type="submit" icon="fas fa-check" {{ $attributes }}>{{ $submit }}</x-admin.button>
    {{ $extra ?? '' }}
</div>
