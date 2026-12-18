<?php

namespace Tests\Feature;

use Tests\TestCase;

class RuntimePusherConfigTest extends TestCase
{
    public function testRuntimePusherKeyIsRenderedWithoutTheSecret(): void
    {
        config()->set('broadcasting.connections.pusher.key', 'public-test-key');
        config()->set('broadcasting.connections.pusher.secret', 'private-test-secret');

        $this->get(route('login'))->assertOk()->assertSeeHtml('window.ZEEPED_PUSHER_APP_KEY')->assertSeeHtml('public-test-key')->assertDontSeeHtml('private-test-secret');
    }
}
