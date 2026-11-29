{{--
    Content form shared by the create and edit pages. `$content` is null when creating.

    Alpine component `contentEditor` (resources/js/alpine/components/content-toggle.js) shows
    only the fields the chosen content type uses, keeps the live preview current and warns
    before unsaved changes are lost. Hidden fields are still submitted. Fields the type does
    not use are printed with x-cloak, so they do not flash before Alpine starts.
--}}
@php
    use App\Models\Content;

    $content ??= null;
    $selectedType = (int) old('contenttype', $content?->contenttype ?? Content::TYPE_USEFUL);
    $selectedRole = (int) old('role', $content?->role ?? Content::ROLE_EVERYONE);
    $selectedStatus = (int) old('status', $content?->status ?? Content::STATUS_ENABLED);
    // Rows from the original seeder wrap their text in literal quotes; do not carry them into the form.
    $unquoted = static fn (?string $value): string => trim((string) $value, '\'"');
    $isUsefulLink = $selectedType === Content::TYPE_USEFUL;
    $isHomepage = $selectedType === Content::TYPE_INDEX;
@endphp

<form method="post" action="{{ $content ? route('admin.content.update', $content) : route('admin.content.store') }}" class="space-y-6"
      x-data="contentEditor"
      data-preview-url="{{ route('admin.content.preview') }}"
      data-content-type="{{ $selectedType }}"
      data-useful-type="{{ Content::TYPE_USEFUL }}"
      data-homepage-type="{{ Content::TYPE_INDEX }}"
      @if($errors->any()) data-dirty @endif>
    @csrf
    @if($content)
        @method('PUT')
    @endif

    <x-form-errors :title="__('Nothing was saved. Correct the highlighted values.')" />

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,28rem)]">
        <x-admin.card class="space-y-6 p-6">
            <x-field label="Title" for="title" name="title" help="Leave blank to save content without a page title.">
                <x-input id="title" name="title" value="{{ old('title', $content?->title) }}" maxlength="255" aria-describedby="title-help" />
            </x-field>

            <x-field label="URL" for="url" name="url" x-show="isUsefulLink" :x-cloak="! $isUsefulLink" help="Where the link goes: a path on this site (/about) or a full address (https://example.com). Leave blank for a text-only entry.">
                <x-input id="url" name="url" value="{{ old('url', $content?->url) }}" maxlength="2000" placeholder="/page-slug or https://example.com" aria-describedby="url-help" />
            </x-field>

            <x-field label="Body" for="body" name="body" help="The text of a Homepage block, or the small print under a Useful Link.">
                <div x-data="tinyMceEditor">
                    <x-textarea id="body" name="body" rows="15" data-tinymce-api-key="{{ config('tinymce.api_key', 'no-api-key') }}" aria-describedby="body-help">{{ old('body', $unquoted($content?->body)) }}</x-textarea>
                </div>
            </x-field>

            <x-field label="Meta description" for="metadescription" name="metadescription" x-show="isHomepage" :x-cloak="! $isHomepage" help="Printed under the block, and used as the page description when this is the first Homepage block.">
                <x-textarea id="metadescription" name="metadescription" rows="3" maxlength="1000" aria-describedby="metadescription-help">{{ old('metadescription', $unquoted($content?->metadescription)) }}</x-textarea>
            </x-field>

            <x-field label="Meta keywords" for="metakeywords" name="metakeywords" x-show="isHomepage" :x-cloak="! $isHomepage" help="Comma-separated. Used as the page keywords when this is the first Homepage block.">
                <x-input id="metakeywords" name="metakeywords" value="{{ old('metakeywords', $unquoted($content?->metakeywords)) }}" maxlength="1000" aria-describedby="metakeywords-help" />
            </x-field>
        </x-admin.card>

        <div class="space-y-6">
            <x-admin.card class="space-y-6 p-6">
                <x-field label="Content type" for="contenttype" name="contenttype" required help="Homepage blocks appear on the front page; Useful Links appear in the sidebar.">
                    <x-select id="contenttype" name="contenttype" required aria-describedby="contenttype-help" x-model="contentType">
                        @foreach($contentTypes as $typeId => $typeName)
                            <option value="{{ $typeId }}" @selected($selectedType === $typeId)>{{ $typeName }}</option>
                        @endforeach
                    </x-select>
                </x-field>

                <x-field label="Visible to" for="role" name="role" required help="Admins and moderators always see everything.">
                    <x-select id="role" name="role" required aria-describedby="role-help">
                        @foreach($roles as $roleId => $roleName)
                            <option value="{{ $roleId }}" @selected($selectedRole === $roleId)>{{ $roleName }}</option>
                        @endforeach
                    </x-select>
                </x-field>

                <x-field label="Status" for="status" name="status" required help="Disabled content is hidden from the site but kept here.">
                    <x-select id="status" name="status" required aria-describedby="status-help">
                        @foreach($statuses as $statusId => $statusName)
                            <option value="{{ $statusId }}" @selected($selectedStatus === $statusId)>{{ $statusName }}</option>
                        @endforeach
                    </x-select>
                </x-field>
            </x-admin.card>

            <x-admin.card class="p-6">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="text-sm font-semibold text-fg">Live preview</h2>
                    <span class="text-xs text-fg-muted" x-show="previewLoading" x-cloak role="status">Updating&hellip;</span>
                </div>
                <p class="mt-1 text-xs leading-5 text-fg-muted">How this content will look on the site. It follows the form as you type; nothing is saved until you press the save button.</p>
                <p class="mt-3 text-sm font-medium text-danger-600 dark:text-danger-400" x-show="previewFailed" x-cloak x-text="previewError" role="alert"></p>
                {{-- Filled from contentEditor. Never add allow-scripts: unsaved markup would run inside the admin session. --}}
                <div class="mt-3">
                    <iframe data-preview-frame sandbox="allow-same-origin" title="Live preview of this content"
                            class="h-96 w-full rounded-lg border bg-canvas"></iframe>
                </div>
            </x-admin.card>

            @if($content)
                <x-admin.card class="p-6">
                    <h2 class="text-sm font-semibold text-fg">History</h2>
                    <dl class="mt-3 space-y-3 text-sm">
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wide text-fg-muted">Created by</dt>
                            <dd class="text-fg">
                                {{ $content->createdByUser?->username ?? 'System' }}
                                @if($content->created_at)
                                    <div class="text-xs text-fg-muted">{{ formatDateTimeSeconds($content->created_at) }} &middot; {{ $content->created_at->diffForHumans() }}</div>
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-wide text-fg-muted">Last edited by</dt>
                            <dd class="text-fg">
                                {{ $content->lastEditorName() }}
                                @if($content->updated_at)
                                    <div class="text-xs text-fg-muted">{{ formatDateTimeSeconds($content->updated_at) }} &middot; {{ $content->updated_at->diffForHumans() }}</div>
                                @endif
                            </dd>
                        </div>
                    </dl>
                </x-admin.card>
            @endif
        </div>
    </div>

    <div class="surface-panel-alt sticky bottom-0 z-10 flex flex-wrap items-center justify-between gap-3 rounded-card border px-4 py-3 shadow-overlay">
        <x-admin.button :href="route('admin.content.index')" tone="gray" icon="fas fa-times">Cancel</x-admin.button>
        <div class="flex flex-wrap items-center gap-3">
            <p class="text-sm font-medium text-warning-700 dark:text-warning-300" x-show="dirty" x-cloak role="status">
                <i aria-hidden="true" class="fas fa-circle-exclamation"></i> Unsaved changes
            </p>
            <x-admin.button type="submit" icon="fas fa-save">{{ $content ? 'Update Content' : 'Create Content' }}</x-admin.button>
        </div>
    </div>
</form>
