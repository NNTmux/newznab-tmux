<?php

declare(strict_types=1);

namespace App\Services\Categorization\Pipes;

use App\Services\Categorization\CategorizationResult;
use App\Services\Categorization\ReleaseContent;
use App\Services\Categorization\ReleaseContext;

/** Only corroborated publications run early. General book guesses still follow music. */
final class PublicationPipe extends AbstractCategorizationPipe
{
    protected int $priority = 15;

    public function getName(): string
    {
        return 'Publication';
    }

    protected function categorize(ReleaseContext $context): CategorizationResult
    {
        if ($context->hasAdultMarkers() || $context->isAdultGroup()) {
            return $this->noMatch();
        }
        $category = ReleaseContent::publication($context->releaseName, $context->groupName, $context->hasDocumentContent());
        if ($category === null && $context->sourceName !== '') {
            $category = ReleaseContent::publication($context->sourceName, $context->groupName, $context->hasDocumentContent());
        }

        return $category === null ? $this->noMatch() : $this->matched($category, 0.96, 'publication');
    }
}
