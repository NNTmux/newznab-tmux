<?php

declare(strict_types=1);

use App\Http\Controllers\Forum\CategoryController;
use App\Http\Controllers\Forum\DiscussionController;
use App\Http\Controllers\Forum\ModerationController;
use Illuminate\Support\Facades\Route;

Route::get('/', [CategoryController::class, 'index'])->name('index');
Route::get('recent', [DiscussionController::class, 'recent'])->name('recent');
Route::get('unread', [DiscussionController::class, 'recent'])->name('unread');
Route::patch('unread/mark-as-read', [DiscussionController::class, 'markRead'])->name('unread.mark-as-read');
Route::get('trash', [DiscussionController::class, 'trash'])->name('trash');

Route::middleware('can:moderate-forum')->group(function () {
    Route::get('manage', [CategoryController::class, 'manage'])->name('category.manage');
    Route::post('c/create', [CategoryController::class, 'save'])->name('category.store');
    Route::patch('c/{category_id}-{category_slug}', [CategoryController::class, 'save'])->whereNumber('category_id')->name('category.update');
    Route::delete('c/{category_id}-{category_slug}', [CategoryController::class, 'delete'])->whereNumber('category_id')->name('category.delete');
    Route::post('bulk/category/reorder', [CategoryController::class, 'reorder'])->name('bulk.category.reorder');
    Route::get('pending-approval/threads', [ModerationController::class, 'threads'])->name('pending-approval.threads');
    Route::get('pending-approval/posts', [ModerationController::class, 'posts'])->name('pending-approval.posts');
    Route::post('bulk/{kind}', [ModerationController::class, 'bulk'])->whereIn('kind', ['post', 'thread'])->name('bulk');
});

Route::prefix('c/{category_id}-{category_slug}')->where(['category_id' => '[1-9][0-9]*'])->group(function () {
    Route::get('/', [CategoryController::class, 'show'])->name('category.show');
    Route::get('t/create', [DiscussionController::class, 'create'])->name('thread.create');
    Route::post('t/create', [DiscussionController::class, 'store'])->middleware('throttle:10,1')->name('thread.store');
});

Route::prefix('t/{thread_id}-{thread_slug}')->where(['thread_id' => '[1-9][0-9]*'])->group(function () {
    Route::get('/', [DiscussionController::class, 'show'])->name('thread.show');
    Route::post('rename', [DiscussionController::class, 'rename'])->name('thread.rename');
    Route::delete('/', [ModerationController::class, 'change'])->name('thread.delete');
    Route::post('restore', [ModerationController::class, 'change'])->name('thread.restore');
    Route::get('reply', [DiscussionController::class, 'reply'])->name('post.create');
    Route::post('reply', [DiscussionController::class, 'respond'])->middleware('throttle:20,1')->name('post.store');
    Route::prefix('p/{post_id}')->where(['post_id' => '[1-9][0-9]*'])->group(function () {
        Route::get('/', [DiscussionController::class, 'permalink'])->name('post.show');
        Route::get('edit', [DiscussionController::class, 'edit'])->name('post.edit');
        Route::patch('/', [DiscussionController::class, 'update'])->name('post.update');
        Route::get('delete', [ModerationController::class, 'confirm'])->name('post.confirm-delete');
        Route::get('restore', [ModerationController::class, 'confirm'])->name('post.confirm-restore');
        Route::delete('/', [ModerationController::class, 'change'])->name('post.delete');
        Route::post('restore',[ModerationController::class, 'change'])->name('post.restore');
    });
});
