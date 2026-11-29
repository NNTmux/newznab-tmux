<?php

namespace Database\Factories;

use App\Models\Content;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Content>
 */
class ContentFactory extends Factory
{
    /**
     * An enabled Useful Link visible to everyone.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(3),
            'url' => '/'.fake()->slug(2).'/',
            'body' => '<p>'.fake()->sentence().'</p>',
            'metadescription' => '',
            'metakeywords' => '',
            'contenttype' => Content::TYPE_USEFUL,
            'status' => Content::STATUS_ENABLED,
            'ordinal' => null,
            'role' => Content::ROLE_EVERYONE,
        ];
    }

    /**
     * A Homepage block.
     */
    public function homepage(): static
    {
        return $this->state(fn (): array => [
            'contenttype' => Content::TYPE_INDEX,
            'url' => null,
        ]);
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['status' => Content::STATUS_DISABLED]);
    }

    /**
     * Restricted to one of the Content::ROLE_* audiences.
     */
    public function visibleTo(int $role): static
    {
        return $this->state(fn (): array => ['role' => $role]);
    }

    /**
     * In the trash, optionally recording who put it there.
     */
    public function trashed(?int $deletedBy = null): static
    {
        return $this->state(fn (): array => [
            'deleted_at' => now(),
            'deleted_by' => $deletedBy,
        ]);
    }
}
