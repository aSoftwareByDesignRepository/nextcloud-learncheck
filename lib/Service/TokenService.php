<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCP\Security\ISecureRandom;

/**
 * Hashed random tokens (tourcheck TokenService pattern): 128-bit random,
 * base64url on the wire, sha256 hash at rest — a DB dump never yields a
 * usable token (verify links, public share links).
 */
final class TokenService
{
	public function __construct(
		private readonly ISecureRandom $random,
	) {
	}

	public function mint(): string
	{
		return rtrim(strtr(base64_encode($this->random->generate(16)), '+/', '-_'), '=');
	}

	public function hash(string $token): string
	{
		return hash('sha256', $token);
	}

	public function verify(string $token, string $storedHash): bool
	{
		return hash_equals($storedHash, $this->hash($token));
	}

	/** Unguessable certificate id — separate surface from verify token. */
	public function mintCertId(): string
	{
		return 'LRC-' . strtoupper(bin2hex($this->random->generate(8)));
	}
}
