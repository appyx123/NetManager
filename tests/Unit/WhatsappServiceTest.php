<?php

namespace Tests\Unit;

use App\Services\WhatsappService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsappServiceTest extends TestCase
{
    public function test_send_attaches_bearer_token_when_configured(): void
    {
        config()->set('services.whatsapp.api_url', 'http://192.168.1.9:3000');
        config()->set('services.whatsapp.token', 'secret-wa-token');

        Http::fake([
            'http://192.168.1.9:3000/send-message' => Http::response(['status' => 'success'], 200),
        ]);

        $sent = WhatsappService::send('081234567890', 'Halo test');

        $this->assertTrue($sent);
        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'http://192.168.1.9:3000/send-message'
                && $request->hasHeader('Authorization', 'Bearer secret-wa-token')
                && $request['number'] === '6281234567890'
                && $request['message'] === 'Halo test';
        });
    }

    public function test_send_omits_authorization_header_when_token_empty(): void
    {
        config()->set('services.whatsapp.api_url', 'http://192.168.1.9:3000');
        config()->set('services.whatsapp.token', '');

        Http::fake([
            'http://192.168.1.9:3000/send-message' => Http::response(['status' => 'success'], 200),
        ]);

        $sent = WhatsappService::send('081234567890', 'Tanpa token');

        $this->assertTrue($sent);
        Http::assertSent(function (Request $request): bool {
            return !$request->hasHeader('Authorization');
        });
    }
}
