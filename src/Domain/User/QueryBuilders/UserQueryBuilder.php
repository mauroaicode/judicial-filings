<?php

declare(strict_types=1);

namespace Src\Domain\User\QueryBuilders;

use Src\Domain\Shared\QueryBuilders\BaseQueryBuilder;
use Src\Domain\Shared\Support\BlindIndex;

/**
 * @extends BaseQueryBuilder<\Src\Domain\User\Models\User>
 */
class UserQueryBuilder extends BaseQueryBuilder
{
    /**
     * Filter users by active status.
     *
     * @return $this
     */
    public function active(): self
    {
        return $this->where('state', 'active');
    }

    /**
     * Filter users by inactive status.
     *
     * @return $this
     */
    public function inactive(): self
    {
        return $this->where('state', 'inactive');
    }

    /**
     * Filter users by email using the HMAC-SHA256 blind index.
     *
     * @return $this
     */
    public function whereEmail(string $email): self
    {
        return $this->where('email_hash', BlindIndex::email($email));
    }

    /**
     * Filter users by slug.
     *
     * @return $this
     */
    public function whereSlug(string $slug): self
    {
        return $this->where('slug', $slug);
    }
}
