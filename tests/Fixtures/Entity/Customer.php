<?php

namespace NetBull\CoreBundle\Tests\Fixtures\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'customer')]
class Customer
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        private int $id,
        #[ORM\Column(length: 80)]
        private string $name,
        // "key" is also the name of a PHP function, which a label path must not be taken for
        #[ORM\Column(name: 'customer_key', length: 20)]
        private string $key,
        #[ORM\Column]
        private bool $active = true,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function __toString(): string
    {
        return $this->name . ' (' . $this->key . ')';
    }
}
