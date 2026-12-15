<section class="user-panel space-y-4">
    <h2><i class="fas fa-sliders" aria-hidden="true"></i> Preferences and notes</h2>
    <label class="block max-w-48">Invites
        <input type="number" name="invites" value="{{ old('invites', $user->invites) }}" min="0" required x-ref="invites" @input="editedInvites = true">
    </label>
    <fieldset>
        <legend class="mb-2 font-medium">Category preferences</legend>
        <div class="flex flex-wrap gap-4">
            @foreach($preferences as $field=>$label)
                <label class="flex items-center gap-2">
                    <input type="hidden" name="{{ $field }}" value="0">
                    <input type="checkbox" name="{{ $field }}" value="1" @checked(old($field, $user->{$field} ?? true))>{{ $label }}
                </label>
            @endforeach
        </div>
    </fieldset>
    <label class="block">Admin notes<textarea name="notes" maxlength="255" rows="3">{{ old('notes', $user->notes) }}</textarea></label>
</section>
