<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** An emailed invitation to a collection, waiting to be accepted. It is deleted when used, so it works once. */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'UNIQ_INVITATION_EMAIL', fields: ['collection', 'email'])]
class CollectionInvitation
{
    private const LIFETIME = '+7 days';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Only the hash is stored: the database alone cannot be used to join a collection. */
    #[ORM\Column(length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column(length: 16)]
    private string $role;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'invitations')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Collections $collection,
        #[ORM\Column(length: 255)]
        private string $email,
    ) {
    }

    /** Sets (or resets) the role and the week to accept, and returns the new token for the link; the old one stops working. */
    public function renew(string $role): string
    {
        $token = bin2hex(random_bytes(16));
        $this->tokenHash = self::hash($token);
        $this->role = $role;
        $this->expiresAt = new \DateTimeImmutable(self::LIFETIME);

        return $token;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCollection(): Collections
    {
        return $this->collection;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function isExpired(): bool
    {
        return $this->expiresAt <= new \DateTimeImmutable();
    }
}
