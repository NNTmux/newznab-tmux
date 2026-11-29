<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Content;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ContentController extends BasePageController
{
    /**
     * Display the front page, the content list, or a single content page.
     *
     * @throws \Exception
     */
    public function show(Request $request): View
    {
        // Content::viewerRole() explains how viewers map onto the content role column.
        $role = Content::viewerRole(isset($this->userdata) ? $this->userdata : null);
        $isAdmin = \in_array($role, [UserRole::ADMIN->value, UserRole::MODERATOR->value], true);

        $contentId = $this->integerInput($request, 'id');
        $contentPage = $this->scalarInput($request, 'page');

        $isFront = false;
        $isSingle = false;
        $meta_title = 'Contents page';
        $meta_keywords = 'contents';
        $meta_description = 'This is the contents page.';

        if ($contentId === 0 && $contentPage === 'content') {
            // Show all content except front page
            $content = $this->getAllButFront($role)->all();
        } elseif ($contentId !== 0 && $contentPage !== '') {
            // A page that is missing, disabled or not for this viewer does not exist for them.
            $contentItem = $this->getContentById($contentId, $role);
            abort_if($contentItem === null, 404);

            $content = [$contentItem];
            $isSingle = true;
            $meta_title = filled($contentItem->title) ? $contentItem->title : $meta_title;
            $meta_description = filled($contentItem->metaDescriptionText()) ? $contentItem->metaDescriptionText() : $meta_description;
        } else {
            // Front page: the first block this viewer may see supplies the page's meta tags.
            $content = $this->getFrontPageContent($role)->all();
            $index = $content[0] ?? null;
            $isFront = true;
            $meta_title = filled($index?->title) ? $index->title : $meta_title;
            $meta_keywords = $index->metakeywords ?? $meta_keywords;
            $meta_description = filled($index?->metaDescriptionText()) ? $index->metaDescriptionText() : $meta_description;
        }

        $this->viewData = array_merge($this->viewData, [
            'content' => $content,
            'admin' => $isAdmin,
            'front' => $isFront,
            'single' => $isSingle,
            'meta_title' => $meta_title,
            'meta_keywords' => $meta_keywords,
            'meta_description' => $meta_description,
        ]);

        return view('content.index', $this->viewData);
    }

    /**
     * Get all active content ordered by type and ordinal.
     *
     * @return Collection<int, Content>
     */
    protected function getActiveContent(): Collection
    {
        return Content::active()->ordered()->get();
    }

    /**
     * Get all content except the front page.
     *
     * @return Collection<int, Content>
     */
    protected function getAllButFront(int $role): Collection
    {
        return Content::query()
            ->where('id', '<>', 1)
            ->active()
            ->forRole($role)
            ->ordered()
            ->get();
    }

    /**
     * Get content by ID with role-based access control.
     */
    protected function getContentById(int $id, int $role): ?Content
    {
        return Content::query()
            ->where('id', $id)
            ->active()
            ->forRole($role)
            ->first();
    }

    /**
     * Get the front page blocks the given viewer role may see.
     *
     * @return Collection<int, Content>
     */
    protected function getFrontPageContent(int $role): Collection
    {
        return Content::frontPage()->forRole($role)->get();
    }
}
