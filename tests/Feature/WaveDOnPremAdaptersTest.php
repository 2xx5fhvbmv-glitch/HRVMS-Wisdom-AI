<?php

namespace Tests\Feature;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Services\Push\FcmPushSender;
use App\Services\Push\NullPushSender;
use App\Services\Push\PushSender;
use App\Services\Visa\OpenRouterDocExtractor;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * People AI wave D, on-prem adapters: S3-compatible storage (MinIO) via the existing wasabi disk, Reverb instead of
 * Pusher, any OpenAI-compatible LLM via services.openrouter.base_url, and the PushSender drivers (fcm / null).
 * Nothing here talks to the network or writes to a real bucket.
 */
class WaveDOnPremAdaptersTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDisk', null);
        parent::tearDown();
    }

    public function test_the_wasabi_disk_talks_to_any_s3_compatible_endpoint_with_path_style()
    {
        config(['filesystems.disks.wasabi' => array_merge(config('filesystems.disks.wasabi'), [
            'key' => 'minio-key', 'secret' => 'minio-secret', 'region' => 'us-east-1', 'bucket' => 'hrvms',
            'endpoint' => 'http://minio.local:9000', 'use_path_style_endpoint' => true,
        ])]);
        $client = Storage::build(config('filesystems.disks.wasabi'))->getClient();

        $this->assertSame('http://minio.local:9000', (string) $client->getEndpoint());
        $this->assertSame('http://minio.local:9000/hrvms/docs/a.pdf', $client->getObjectUrl('hrvms', 'docs/a.pdf'), 'path-style URL, no bucket subdomain');

        config(['settings.storage_driver' => 'wasabi']);
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDriver', null);
        $this->assertTrue(StorageHelper::isCloud(), 'signed URLs are used for the S3-compatible disk');
        (new \ReflectionClass(StorageHelper::class))->setStaticPropertyValue('cachedDriver', null);
    }

    public function test_reverb_replaces_pusher_through_config_only()
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb' => array_merge(config('broadcasting.connections.reverb'), [
            'key' => 'rk', 'secret' => 'rs', 'app_id' => 'ri',
            'options' => ['host' => '10.0.0.5', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
            'client' => ['host' => 'hr.customer.local', 'port' => 443, 'scheme' => 'https'],
        ])]);
        $broadcaster = Broadcast::connection();
        $this->assertInstanceOf(PusherBroadcaster::class, $broadcaster);
        $settings = $broadcaster->getPusher()->getSettings();
        $this->assertSame('10.0.0.5', $settings['host']);
        $this->assertEquals(8080, $settings['port']);

        $html = Blade::render(file_get_contents(resource_path('views/partials/pusher-init.blade.php')));
        $this->assertStringContainsString('new Pusher("rk"', $html);
        $this->assertStringContainsString('wsHost: "hr.customer.local"', $html);
        $this->assertStringContainsString('forceTLS: true', $html);

        // Pusher mode keeps the cloud cluster and no wsHost.
        config(['broadcasting.default' => 'pusher', 'broadcasting.connections.pusher.key' => 'pk', 'broadcasting.connections.pusher.options.cluster' => 'ap2']);
        $html = Blade::render(file_get_contents(resource_path('views/partials/pusher-init.blade.php')));
        $this->assertStringContainsString('new Pusher("pk"', $html);
        $this->assertStringContainsString('cluster: "ap2"', $html);
    }

    public function test_push_driver_switch_and_null_driver_sends_nothing()
    {
        $this->assertInstanceOf(FcmPushSender::class, app(PushSender::class), 'fcm is the default');

        config(['services.push.driver' => 'null']);
        $this->assertInstanceOf(NullPushSender::class, app(PushSender::class));
        config(['services.push.driver' => 'log']);
        $this->assertInstanceOf(NullPushSender::class, app(PushSender::class));

        Cache::forget('fcm_oauth_access_token');
        $result = Common::sendPushNotificationForMobile(['["token-a","token-b"]'], 'Title', 'Body', 'Test', null, null, null, null);
        $this->assertInstanceOf(JsonResponse::class, $result, 'same shape as the FCM success response');
        $this->assertSame([], $result->getData(true)['response']);
        $this->assertFalse(Cache::has('fcm_oauth_access_token'), 'no Google OAuth round trip was made');
    }

    public function test_llm_calls_follow_the_configured_openai_compatible_base_url()
    {
        config(['services.openrouter.base_url' => 'http://vllm.local:8000/v1/', 'services.openrouter.key' => 'local-key',
            'services.openrouter.vision_model' => 'qwen2-vl']);
        Http::preventStrayRequests();
        Http::fake(['http://vllm.local:8000/*' => Http::response(['choices' => [['message' => ['content' => '{"Name":"A"}']]]])]);

        $out = (new OpenRouterDocExtractor())->extract(UploadedFile::fake()->createWithContent('passport.pdf', '%PDF-1.4 test'), 'passport');

        $this->assertSame('done', $out['status']);
        Http::assertSent(fn ($request) => $request->url() === 'http://vllm.local:8000/v1/chat/completions'
            && $request['model'] === 'qwen2-vl' && $request->hasHeader('Authorization', 'Bearer local-key'));
    }
}
