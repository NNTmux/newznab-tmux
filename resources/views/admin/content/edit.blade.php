@extends('layouts.admin')

@section('content')
<div class="space-y-6">
    <x-admin.page-header :title="$title" icon="fas fa-edit">
        <x-slot:actions>
            <x-admin.button :href="route('admin.content.index')" tone="gray" icon="fas fa-arrow-left">Back to List</x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    @include('admin.content.partials.form', ['content' => $content])
</div>
@endsection
