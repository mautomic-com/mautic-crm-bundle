<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\FormEntity;
use MauticPlugin\MautomicCrmBundle\Mail\MailException;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;
use Symfony\Component\Validator\Mapping\ClassMetadata;

/**
 * A mailbox that the team handles together in the CRM inbox. All its messages come in.
 */
class Mailbox extends FormEntity
{
    public const SSL  = 'ssl';
    public const TLS  = 'tls';
    public const NONE = 'none';

    public const SECURITY = [self::SSL, self::TLS, self::NONE];

    public const PASSWORD  = 'password';
    public const GOOGLE    = 'google';
    public const MICROSOFT = 'microsoft';

    /** Ways to sign in */
    public const AUTH = [self::PASSWORD, self::GOOGLE, self::MICROSOFT];

    private ?int $id = null;

    private ?string $name = null;

    private ?string $email = null;

    private ?string $username = null;

    /** Encrypted with the secret key of this Mautic */
    private ?string $password = null;

    private string $auth = self::PASSWORD;

    /** From Google or Microsoft, encrypted like the password; null until somebody signs in there */
    private ?string $token = null;

    private ?string $imapHost = null;

    private int $imapPort = 993;

    private string $imapSecurity = self::SSL;

    private ?string $smtpHost = null;

    private int $smtpPort = 465;

    private string $smtpSecurity = self::SSL;

    /** Older messages stay only in the mailbox */
    private \DateTimeInterface $since;

    /** @var array<string, array{validity: int, uid: int}> how far each folder has been read */
    private array $folders = [];

    private ?\DateTimeInterface $lockedUntil = null;

    private ?\DateTimeInterface $checkedAt = null;

    /** Translation key of what went wrong the last time, and what the server said */
    private ?string $error = null;

    private ?string $errorDetail = null;

    public function __construct()
    {
        $this->since = new \DateTime('-30 days midnight');
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable('mautomic_mailboxes')
            ->setCustomRepositoryClass(MailboxRepository::class);

        $builder->addId();

        $builder->addNamedField('name', 'string', 'name');
        $builder->addNamedField('email', 'string', 'email');
        $builder->addNamedField('username', 'string', 'username', true);
        $builder->addNamedField('password', 'text', 'password');
        $builder->createField('auth', 'string')->length(191)->option('default', self::PASSWORD)->build();
        $builder->addNamedField('token', 'text', 'token', true);
        $builder->addNamedField('imapHost', 'string', 'imap_host');
        $builder->addNamedField('imapPort', 'integer', 'imap_port');
        $builder->addNamedField('imapSecurity', 'string', 'imap_security');
        $builder->addNamedField('smtpHost', 'string', 'smtp_host');
        $builder->addNamedField('smtpPort', 'integer', 'smtp_port');
        $builder->addNamedField('smtpSecurity', 'string', 'smtp_security');
        $builder->addNamedField('since', 'date', 'since');
        $builder->addNamedField('folders', 'json', 'folders');
        $builder->addNamedField('lockedUntil', 'datetime', 'locked_until', true);
        $builder->addNamedField('checkedAt', 'datetime', 'checked_at', true);
        $builder->addNamedField('error', 'string', 'error', true);
        $builder->addNamedField('errorDetail', 'text', 'error_detail', true);
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint('name', new NotBlank(['message' => 'mautomic_crm.mailbox.name.required']));
        $metadata->addPropertyConstraint('name', new Length(['max' => 191]));
        $metadata->addPropertyConstraint('email', new NotBlank(['message' => 'mautomic_crm.mailbox.email.required']));
        $metadata->addPropertyConstraint('email', new Email(['message' => 'mautomic_crm.mailbox.email.required']));
        $metadata->addPropertyConstraint('email', new Length(['max' => 191]));
        $metadata->addPropertyConstraint('username', new Length(['max' => 191]));
        $metadata->addPropertyConstraint('auth', new Choice(['choices' => self::AUTH]));

        foreach (['imap', 'smtp'] as $kind) {
            $metadata->addPropertyConstraint($kind.'Host', new NotBlank(['message' => 'mautomic_crm.mailbox.host.required']));
            $metadata->addPropertyConstraint($kind.'Host', new Regex(['pattern' => '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', 'message' => 'mautomic_crm.mailbox.host.required']));
            $metadata->addPropertyConstraint($kind.'Host', new Length(['max' => 191]));
            $metadata->addPropertyConstraint($kind.'Port', new Range(['min' => 1, 'max' => 65535]));
            $metadata->addPropertyConstraint($kind.'Security', new Choice(['choices' => self::SECURITY]));
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->isChanged('name', $name);
        $this->name = $name;

        return $this;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): self
    {
        $email = null === $email ? null : mb_strtolower(trim($email));
        $this->isChanged('email', $email);
        $this->email = $email;

        return $this;
    }

    /**
     * Most servers take the email address.
     */
    public function getUsername(): ?string
    {
        return $this->username ?? $this->email;
    }

    public function setUsername(?string $username): self
    {
        $this->isChanged('username', $username);
        $this->username = $username;

        return $this;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * @param string $password encrypted, see Mail\MailConnection
     */
    public function setPassword(string $password): self
    {
        $this->password = $password;

        return $this;
    }

    public function getAuth(): string
    {
        return $this->auth;
    }

    public function setAuth(?string $auth): self
    {
        $this->isChanged('auth', $auth);
        $this->auth = $auth ?? self::PASSWORD;

        return $this;
    }

    public function hasPassword(): bool
    {
        return self::PASSWORD === $this->auth;
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    /**
     * @param string|null $token encrypted, see Mail\OAuth\AccessTokens
     */
    public function setToken(?string $token): self
    {
        $this->token = $token;

        return $this;
    }

    /**
     * Whether nobody has signed in yet at Google or Microsoft, or has to do it again.
     */
    public function needsSignIn(): bool
    {
        return !$this->hasPassword() && (null === $this->token || MailException::SIGN_IN === $this->error);
    }

    public function getImapHost(): ?string
    {
        return $this->imapHost;
    }

    public function setImapHost(?string $host): self
    {
        $this->isChanged('imapHost', $host);
        $this->imapHost = $host;

        return $this;
    }

    public function getImapPort(): int
    {
        return $this->imapPort;
    }

    public function setImapPort(?int $port): self
    {
        $this->isChanged('imapPort', $port);
        $this->imapPort = $port ?? 0;

        return $this;
    }

    public function getImapSecurity(): string
    {
        return $this->imapSecurity;
    }

    public function setImapSecurity(?string $security): self
    {
        $this->isChanged('imapSecurity', $security);
        $this->imapSecurity = $security ?? '';

        return $this;
    }

    public function getSmtpHost(): ?string
    {
        return $this->smtpHost;
    }

    public function setSmtpHost(?string $host): self
    {
        $this->isChanged('smtpHost', $host);
        $this->smtpHost = $host;

        return $this;
    }

    public function getSmtpPort(): int
    {
        return $this->smtpPort;
    }

    public function setSmtpPort(?int $port): self
    {
        $this->isChanged('smtpPort', $port);
        $this->smtpPort = $port ?? 0;

        return $this;
    }

    public function getSmtpSecurity(): string
    {
        return $this->smtpSecurity;
    }

    public function setSmtpSecurity(?string $security): self
    {
        $this->isChanged('smtpSecurity', $security);
        $this->smtpSecurity = $security ?? '';

        return $this;
    }

    public function getSince(): \DateTimeInterface
    {
        return $this->since;
    }

    public function setSince(\DateTimeInterface $since): self
    {
        $this->since = $since;

        return $this;
    }

    /**
     * @return array{validity: int, uid: int}|null null when it has not been read yet
     */
    public function getPosition(string $folder): ?array
    {
        return $this->folders[$folder] ?? null;
    }

    public function setPosition(string $folder, int $validity, int $uid): self
    {
        $this->folders[$folder] = ['validity' => $validity, 'uid' => $uid];

        return $this;
    }

    /**
     * @return array<string, array{validity: int, uid: int}>
     */
    public function getPositions(): array
    {
        return $this->folders;
    }

    /**
     * Another mailbox behind the same settings, so everything is new. Messages that are here already don't come twice.
     */
    public function forgetPositions(): self
    {
        $this->folders = [];

        return $this;
    }

    public function getCheckedAt(): ?\DateTimeInterface
    {
        return $this->checkedAt;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getErrorDetail(): ?string
    {
        return $this->errorDetail;
    }

    public function setChecked(\DateTimeInterface $now, ?string $error = null, ?string $detail = null): self
    {
        $this->checkedAt   = $now;
        $this->error       = $error;
        $this->errorDetail = $detail;

        return $this;
    }

    public function clearError(): self
    {
        $this->error       = null;
        $this->errorDetail = null;

        return $this;
    }
}
