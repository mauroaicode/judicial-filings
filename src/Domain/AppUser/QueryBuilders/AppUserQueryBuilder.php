<?php

declare(strict_types=1);

namespace Src\Domain\AppUser\QueryBuilders;

use Src\Domain\Shared\QueryBuilders\BaseQueryBuilder;
use Src\Domain\Shared\Support\BlindIndex;

/**
 * @template TModelClass of \Src\Domain\AppUser\Models\AppUser
 *
 * @extends BaseQueryBuilder<TModelClass>
 */
class AppUserQueryBuilder extends BaseQueryBuilder
{
    /**
     * Filters by identification using its HMAC-SHA256 blind index.
     *
     * @return $this
     */
    public function withIdentification(string $identification): static
    {
        $this->where('identification_hash', BlindIndex::document($identification));

        return $this;
    }

    /**
     * Filters by email using its HMAC-SHA256 blind index.
     *
     * @return $this
     */
    public function withEmail(string $email): static
    {
        $this->where('email_hash', BlindIndex::email($email));

        return $this;
    }
}
