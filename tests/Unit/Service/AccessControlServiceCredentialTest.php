<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\Authentication\Exceptions\InvalidTokenException;
use OCP\Authentication\Token\IProvider as ITokenProvider;
use OCP\Authentication\Token\IToken;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class AccessControlServiceCredentialTest extends TestCase
{
	private IUserSession&MockObject $userSession;
	private IUserManager&MockObject $users;
	private IRequest&MockObject $request;
	private ITokenProvider&MockObject $tokens;
	private AccessControlService $acl;

	protected function setUp(): void
	{
		parent::setUp();
		$this->userSession = $this->createMock(IUserSession::class);
		$this->users = $this->createMock(IUserManager::class);
		$this->request = $this->createMock(IRequest::class);
		$this->tokens = $this->createMock(ITokenProvider::class);
		$this->acl = new AccessControlService(
			$this->createMock(SettingsService::class),
			$this->createMock(IGroupManager::class),
			$this->userSession,
			$this->users,
			$this->request,
			$this->tokens,
		);
	}

	private function basicHeader(string $login, string $secret): void
	{
		$this->request->method('getHeader')->willReturnCallback(
			static fn (string $header): string => strtolower($header) === 'authorization'
				? 'Basic ' . base64_encode($login . ':' . $secret)
				: ''
		);
	}

	private function staleSession(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('stale-cookie-user');
		$this->userSession->method('getUser')->willReturn($user);
	}

	public function testBasicAppPasswordResolvesTokenOwnerNotSession(): void
	{
		$this->basicHeader('learner', 'app-token');
		$this->staleSession();
		$token = $this->createMock(IToken::class);
		$token->method('getUID')->willReturn('learner');
		$token->method('getLoginName')->willReturn('learner');
		$this->tokens->method('getToken')->with('app-token')->willReturn($token);

		self::assertSame('learner', $this->acl->currentUid());
	}

	public function testBasicAccountPasswordResolvesLoginNotSession(): void
	{
		$this->basicHeader('learner', 'account-password');
		$this->staleSession();
		$this->tokens->method('getToken')->willThrowException(new InvalidTokenException());
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner');
		$this->users->method('checkPassword')->with('learner', 'account-password')->willReturn($user);

		self::assertSame('learner', $this->acl->currentUid());
	}

	public function testUnverifiableBasicFailsClosedDespiteSession(): void
	{
		$this->basicHeader('learner', 'bogus');
		$this->staleSession();
		$this->tokens->method('getToken')->willThrowException(new InvalidTokenException());
		$this->users->method('checkPassword')->willReturn(false);

		self::assertNull($this->acl->currentUid());
	}

	public function testNoAuthorizationFallsBackToSession(): void
	{
		$this->staleSession();
		self::assertSame('stale-cookie-user', $this->acl->currentUid());
	}
}
