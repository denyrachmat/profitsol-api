<?php

namespace Tests\Unit\PROMASYS;

use App\Services\PROMASYS\KbActorResolver;
use Illuminate\Auth\AuthenticationException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class KbActorResolverTest extends TestCase
{
    private KbActorResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new KbActorResolver();
    }

    public function test_resolves_user_actor(): void
    {
        $this->assertSame(
            ['username' => 'deny', 'type' => 'user'],
            $this->resolver->fromUser((object) ['username' => ' deny '])
        );
    }

    public function test_rejects_user_without_username(): void
    {
        $this->expectException(AuthenticationException::class);
        $this->resolver->fromUser((object) ['username' => '']);
    }

    public function test_accepts_system_actor_types(): void
    {
        foreach (KbActorResolver::SYSTEM_TYPES as $type) {
            $this->assertSame(
                ['username' => 'job', 'type' => $type],
                $this->resolver->system('job', $type)
            );
        }
    }

    public function test_rejects_invalid_system_actor_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->system('job', 'robot');
    }

    public function test_rejects_empty_system_username(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->resolver->system('   ');
    }
}
