<?php

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_USERNAME', fields: ['username'])]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_EMAIL', fields: ['email'])]
#[UniqueEntity(fields: ['username'], message: 'There is already an account with this username')]
#[UniqueEntity(fields: ['email'], message: 'There is already an account with this email')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    #[Assert\NotBlank(message: 'Please enter a username')]
    #[Assert\Length(max: 180)]
    // the name is part of profile addresses, so no slashes or other URL characters
    #[Assert\Regex('/^[\p{L}\p{N}][\p{L}\p{N}_. -]*$/u', message: 'Use letters, numbers, spaces, dots, dashes and underscores, starting with a letter or number.')]
    private ?string $username = null;
    
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Please enter an email')]
    // strict: the default lets through addresses like a..b@ that the mailer then refuses, after the account is saved
    #[Assert\Email(mode: Assert\Email::VALIDATION_MODE_STRICT)]
    #[Assert\Length(max: 255)]
    private ?string $email = null;

    /**
     * @var list<string> The user roles
     */
    #[ORM\Column]
    private array $roles = [];

    /**
     * @var string The hashed password
     */
    #[ORM\Column]
    private ?string $password = null;

    /**
     * @var Collection<int, Collections>
     */
    #[ORM\OneToMany(targetEntity: Collections::class, mappedBy: 'owner')]
    private Collection $collectionsOwned;

    /**
     * @var Collection<int, Collections>
     */
    #[ORM\ManyToMany(targetEntity: Collections::class, mappedBy: 'contributors')]
    private Collection $collectionsContributor;

    /**
     * @var Collection<int, Collections>
     */
    #[ORM\ManyToMany(targetEntity: Collections::class, mappedBy: 'viewers')]
    private Collection $collectionsViewer;

    /**
     * @var Collection<int, Collections>
     */
    #[ORM\ManyToMany(targetEntity: Collections::class, mappedBy: 'followers')]
    private Collection $collectionsFollowed;

    /**
     * Users this user follows.
     *
     * @var Collection<int, User>
     */
    #[ORM\ManyToMany(targetEntity: self::class, inversedBy: 'followers')]
    #[ORM\JoinTable(name: 'user_follows')]
    #[ORM\JoinColumn(name: 'follower_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'followed_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Collection $following;

    /**
     * @var Collection<int, User>
     */
    #[ORM\ManyToMany(targetEntity: self::class, mappedBy: 'following')]
    private Collection $followers;

    #[ORM\Column]
    private bool $isVerified = false;

    /** Which editions a novel series is offered in first: a key of HardcoverProvider::LANGUAGES. */
    #[ORM\Column(length: 2, options: ['default' => 'en'])]
    private string $bookLanguage = 'en';

    public function __construct()
    {
        $this->collectionsOwned = new ArrayCollection();
        $this->collectionsContributor = new ArrayCollection();
        $this->collectionsViewer = new ArrayCollection();
        $this->collectionsFollowed = new ArrayCollection();
        $this->following = new ArrayCollection();
        $this->followers = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBookLanguage(): string
    {
        return $this->bookLanguage;
    }

    public function setBookLanguage(string $bookLanguage): static
    {
        $this->bookLanguage = $bookLanguage;

        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(string $username): static
    {
        $this->username = $username;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->username;
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * What the session keeps of a logged-in user, and no more: the rest is loaded again on every request, and saving the
     * whole object took along every list the page had loaded. The password hash is only kept as its CRC32C, which is
     * enough to log the session out once the password changes (supported since Symfony 7.3).
     */
    public function __serialize(): array
    {
        // the keys PHP gives private properties, so that they are filled in again when the session is read
        $key = "\0".self::class."\0";

        return [
            $key.'id' => $this->id,
            $key.'username' => $this->username,
            $key.'roles' => $this->roles,
            $key.'password' => hash('crc32c', (string) $this->password),
        ];
    }

    /**
     * @return Collection<int, Collections>
     */
    public function getCollectionsOwned(): Collection
    {
        return $this->collectionsOwned;
    }

    public function addCollectionsOwned(Collections $collection): static
    {
        if (!$this->collectionsOwned->contains($collection)) {
            $this->collectionsOwned->add($collection);
            $collection->setOwner($this);
        }

        return $this;
    }

    public function removeCollectionsOwned(Collections $collection): static
    {
        if ($this->collectionsOwned->removeElement($collection)) {
            // set the owning side to null (unless already changed)
            if ($collection->getOwner() === $this) {
                $collection->setOwner(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, Collections>
     */
    public function getCollectionsContributor(): Collection
    {
        return $this->collectionsContributor;
    }

    public function addCollectionsContributor(Collections $collectionsContributor): static
    {
        if (!$this->collectionsContributor->contains($collectionsContributor)) {
            $this->collectionsContributor->add($collectionsContributor);
            $collectionsContributor->addContributor($this);
        }

        return $this;
    }

    public function removeCollectionsContributor(Collections $collectionsContributor): static
    {
        if ($this->collectionsContributor->removeElement($collectionsContributor)) {
            $collectionsContributor->removeContributor($this);
        }

        return $this;
    }

    /**
     * @return Collection<int, Collections>
     */
    public function getCollectionsViewer(): Collection
    {
        return $this->collectionsViewer;
    }

    public function addCollectionsViewer(Collections $collectionsViewer): static
    {
        if (!$this->collectionsViewer->contains($collectionsViewer)) {
            $this->collectionsViewer->add($collectionsViewer);
            $collectionsViewer->addViewer($this);    
        }
    
        return $this;
    }

    public function removeCollectionsViewer(Collections $collectionsViewer): static
    {
        if ($this->collectionsViewer->removeElement($collectionsViewer)) {
            $collectionsViewer->removeViewer($this);
        }

        return $this;
    }

    /**
     * @return Collection<int, Collections>
     */
    public function getCollectionsFollowed(): Collection
    {
        return $this->collectionsFollowed;
    }

    public function addCollectionsFollowed(Collections $collection): static
    {
        if (!$this->collectionsFollowed->contains($collection)) {
            $this->collectionsFollowed->add($collection);
            $collection->addFollower($this);
        }

        return $this;
    }

    public function removeCollectionsFollowed(Collections $collection): static
    {
        if ($this->collectionsFollowed->removeElement($collection)) {
            $collection->removeFollower($this);
        }

        return $this;
    }

    /**
     * @return Collection<int, User>
     */
    public function getFollowing(): Collection
    {
        return $this->following;
    }

    /**
     * @return Collection<int, User>
     */
    public function getFollowers(): Collection
    {
        return $this->followers;
    }

    public function follow(User $user): static
    {
        if ($user !== $this && !$this->following->contains($user)) {
            $this->following->add($user);
            $user->followers->add($this);
        }

        return $this;
    }

    public function unfollow(User $user): static
    {
        if ($this->following->removeElement($user)) {
            $user->followers->removeElement($this);
        }

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function isVerified(): bool
    {
        return $this->isVerified;
    }

    public function setIsVerified(bool $isVerified): static
    {
        $this->isVerified = $isVerified;

        return $this;
    }
}
