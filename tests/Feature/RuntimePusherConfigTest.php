<?php

namespace Tests\Feature;

use Tests\TestCase;

class RuntimePusherConfigTest extends TestCase
{
    public function testRuntimePusherKeyIsRenderedWithoutTheSecret(): void
    {
        config()->set('broadcasting.connections.pusher.key', 'public-test-key');
        config()->set('broadcasting.connections.pusher.secret', 'private-test-secret');

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('window.ZEEPED_PUSHER_APP_KEY', false)
            ->assertSee('public-test-key', false)
            ->assertDontSee('private-test-secret', false);
    }
}
