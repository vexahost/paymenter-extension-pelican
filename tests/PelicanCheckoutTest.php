<?php

namespace Paymenter\Extensions\Servers\Pelican\Tests;

use App\Helpers\ExtensionHelper;
use App\Models\Cart;
use App\Models\Extension;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Paymenter\Extensions\Servers\Pelican\Pelican;
use Tests\TestCase;

class PelicanCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const IMAGES = [
        'Java 25' => 'ghcr.io/test/java_25',
        'Java 21' => 'ghcr.io/test/java_21',
        'Java 17' => 'ghcr.io/test/java_17',
        'Java 8' => 'ghcr.io/test/java_8',
    ];

    private const WORLD = 'https://example.com/world.zip';

    private const INVALID_MAPS = [
        'http://example.com/world.zip',
        'https://example.com/my world.zip',
        "https://example.com/world.zip\n",
        'javascript:alert(1)',
        'example.com/world.zip',
        'https://example.com/wörld.zip',
    ];

    private const INVALID_VERSIONS = ['', '1', 'latest', '1.20.x', '1.20.1.1', ' 1.20.1', "1.20.1\n"];

    private $product;

    private array $requests = [];

    private bool $eggDown = false;

    private bool $eggHasWorld = false;

    /** Panel users by page, as [id, email] pairs. */
    private array $panelUsers = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        (new Pelican([]))->boot();

        $extension = Extension::create(['name' => 'Pelican', 'extension' => 'Pelican', 'type' => 'server', 'enabled' => true]);
        // The product reads its settings through the Server model, which has its own morph type
        $server = Server::findOrFail($extension->id);
        $server->settings()->create(['key' => 'host', 'value' => 'https://pelican.test']);
        $server->settings()->create(['key' => 'api_key', 'value' => 'peli_test']);

        $this->product = $this->createProduct(['server_id' => $extension->id]);
        foreach (['egg_id' => 5, 'memory' => 2048, 'swap' => 0, 'disk' => 10240, 'io' => 500, 'cpu' => 100, 'databases' => 1, 'additional_allocations' => 0, 'backups' => 1] as $key => $value) {
            $this->product->product->settings()->create(['key' => $key, 'value' => $value]);
        }

        Http::fake(function (Request $request) {
            $this->requests[] = $request;

            return match (true) {
                $this->eggDown && str_contains($request->url(), '/api/application/eggs/') => Http::response([], 500),
                $request->method() === 'GET' && str_contains($request->url(), '/api/application/eggs/5') => Http::response(['attributes' => [
                    'id' => 5,
                    'docker_image' => self::IMAGES['Java 25'],
                    'docker_images' => self::IMAGES,
                    'startup' => 'java -jar server.jar',
                    'relationships' => ['variables' => ['data' => [
                        ['attributes' => ['env_variable' => 'TYPE', 'default_value' => 'VANILLA']],
                        ['attributes' => ['env_variable' => 'MODRINTH_MODPACK', 'default_value' => '']],
                        ['attributes' => ['env_variable' => 'VERSION', 'default_value' => 'LATEST']],
                        ...($this->eggHasWorld ? [['attributes' => ['env_variable' => 'WORLD', 'default_value' => '']]] : []),
                    ]]],
                ]]),
                $request->method() === 'GET' && str_contains($request->url(), '/servers/external/') => Http::response(['errors' => []], 404),
                $request->method() === 'GET' && str_contains($request->url(), '/api/application/users') => Http::response([
                    'data' => array_map(fn (array $user) => ['attributes' => ['id' => $user[0], 'email' => $user[1]]], $this->panelUsers[$request['page'] - 1] ?? []),
                    'meta' => ['pagination' => ['total_pages' => count($this->panelUsers)]],
                ]),
                $request->method() === 'POST' && str_ends_with($request->url(), '/api/application/users') => Http::response(['attributes' => ['id' => 7]]),
                $request->method() === 'POST' && str_contains($request->url(), '/api/application/servers') => Http::response(['attributes' => ['id' => 1, 'identifier' => 'abc']]),
                default => Http::response([], 500),
            };
        });
    }

    /** Opens the checkout page with the given URL query. */
    private function checkoutPage(array $query = [])
    {
        return Livewire::withQueryParams(['config' => $query])->test('products.checkout', [
            'category' => $this->product->product->category,
            'product' => $this->product->product->slug,
        ]);
    }

    private function savedCheckoutConfig(): array
    {
        Once::flush();

        return (array) Cart::firstOrFail()->items()->first()->checkout_config;
    }

    /** Creates a service the way Cart does, with the checkout config as properties, then provisions it. */
    private function provision(array $properties, ?User $user = null): array
    {
        $service = Service::factory()->create([
            'user_id' => ($user ?? User::factory()->create())->id,
            'product_id' => $this->product->product->id,
            'plan_id' => $this->product->plan->id,
        ]);
        foreach ($properties as $key => $value) {
            $service->properties()->create(['key' => $key, 'value' => $value]);
        }
        $this->requests = [];

        ExtensionHelper::createServer($service);

        $post = collect($this->requests)->first(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/api/application/servers'));
        $this->assertNotNull($post, 'no server creation request was sent');

        return $post->data();
    }

    private function createdPanelUsers(): int
    {
        return count(array_filter($this->requests, fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/api/application/users')));
    }

    private static function tooLongMap(): string
    {
        return 'https://example.com/' . str_repeat('a', 232) . '.zip';
    }

    public function test_url_prefills_both_fields_and_they_reach_the_service(): void
    {
        $component = $this->checkoutPage(['modpack' => 'aged', 'java' => 'Java 21']);
        $component->assertSet('checkoutConfig.modpack', 'aged')->assertSet('checkoutConfig.java', 'Java 21');
        $component->call('checkout')->assertHasNoErrors();

        $this->assertSame(['modpack' => 'aged', 'java' => 'Java 21'], $this->savedCheckoutConfig());
    }

    public function test_create_server_sends_modpack_and_java_image(): void
    {
        $payload = $this->provision(['modpack' => 'aged', 'java' => 'Java 21']);

        $this->assertSame('MODRINTH', $payload['environment']['TYPE']);
        $this->assertSame('aged', $payload['environment']['MODRINTH_MODPACK']);
        $this->assertSame('LATEST', $payload['environment']['VERSION']);
        $this->assertSame(self::IMAGES['Java 21'], $payload['docker_image']);
    }

    public function test_payload_without_the_fields_is_unchanged(): void
    {
        $payload = $this->provision([]);
        $id = Service::latest('id')->value('id');

        $this->assertSame([
            'external_id' => (string) $id,
            'name' => 'Test Product #' . $id,
            'user' => 7,
            'egg' => '5',
            'docker_image' => self::IMAGES['Java 25'],
            'startup' => 'java -jar server.jar',
            'environment' => ['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => 'LATEST'],
            'skip_scripts' => false,
            'oom_disabled' => true,
            'limits' => ['memory' => 2048, 'swap' => 0, 'disk' => 10240, 'io' => 500, 'threads' => null, 'cpu' => 100],
            'feature_limits' => ['databases' => '1', 'allocations' => 1, 'backups' => '1'],
            'start_on_completion' => false,
            'deploy' => ['locations' => [], 'dedicated_ip' => false, 'port_range' => ['25000-26000'], 'tags' => ['PaymenterDeployment']],
        ], $payload);
    }

    public function test_server_goes_to_the_panel_user_with_the_same_email(): void
    {
        $this->panelUsers = [[[3, 'joann@example.com']], [[4, 'Ann@Example.com']]];

        $payload = $this->provision([], User::factory()->create(['email' => 'ann@example.com']));

        $this->assertSame(4, $payload['user']);
        $this->assertSame(0, $this->createdPanelUsers());
    }

    public function test_email_case_is_ignored_for_accented_letters(): void
    {
        $this->panelUsers = [[[5, 'émile@example.com']]];

        $payload = $this->provision([], User::factory()->create(['email' => 'Émile@example.com']));

        $this->assertSame(5, $payload['user']);
    }

    public function test_a_similar_email_does_not_receive_the_server(): void
    {
        $this->panelUsers = [[[3, 'joann@example.com']]];

        $payload = $this->provision([], User::factory()->create(['email' => 'ann@example.com']));

        $this->assertSame(7, $payload['user']);
        $this->assertSame(1, $this->createdPanelUsers());
    }

    public function test_plain_checkout_saves_no_fields_and_gives_the_same_payload(): void
    {
        $this->checkoutPage()->call('checkout');
        $config = $this->savedCheckoutConfig();
        $this->assertSame([], $config);

        $payload = $this->provision($config);
        $this->assertSame(['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => 'LATEST'], $payload['environment']);
        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
    }

    public function test_no_fields_without_a_modpack_in_the_link(): void
    {
        $config = fn (array $values) => ExtensionHelper::getCheckoutConfig($this->product->product, $values);

        $this->assertSame([], $config([]));
        $this->assertSame([], $config(['java' => 'Java 21']));
        $this->assertSame([], $config(['modpack' => '', 'java' => 'Java 21']));
        $this->assertSame([], $config(['modpack' => ['aged']]));
        $this->assertSame(['modpack' => 'text', 'java' => 'select'], collect($config(['modpack' => 'aged']))->pluck('type', 'name')->all());
    }

    public function test_java_without_a_modpack_uses_the_egg_default_image(): void
    {
        $payload = $this->provision(['java' => 'Java 21']);

        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
    }

    public function test_clearing_the_modpack_drops_both_fields_and_the_order_still_works(): void
    {
        $component = $this->checkoutPage(['modpack' => 'aged', 'java' => 'Java 21']);
        $component->assertSee('Java version');

        $component->set('checkoutConfig.modpack', '')->assertDontSee('Java version')->call('checkout')->assertHasNoErrors();

        $config = $this->savedCheckoutConfig();
        $this->assertSame([], $config);

        $payload = $this->provision($config);
        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
        $this->assertSame(['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => 'LATEST'], $payload['environment']);
    }

    public function test_java_declared_after_a_pelican_outage_must_be_chosen(): void
    {
        $this->eggDown = true;
        $component = $this->checkoutPage(['modpack' => 'aged']);

        $this->eggDown = false;
        Cache::flush();
        Once::flush();
        $component->call('checkout')->assertHasErrors('checkoutConfig.java');
        $this->assertSame(0, Cart::count());

        $component->set('checkoutConfig.java', 'Java 21')->call('checkout')->assertHasNoErrors();
    }

    public function test_no_fields_and_a_working_checkout_while_pelican_is_down(): void
    {
        $this->eggDown = true;

        $this->assertSame([], ExtensionHelper::getCheckoutConfig($this->product->product, ['modpack' => 'aged']));
        $this->checkoutPage(['modpack' => 'aged'])->call('checkout');
        $this->assertSame([], $this->savedCheckoutConfig());
    }

    public function test_unknown_java_label_falls_back_to_the_egg_default(): void
    {
        Log::spy();

        $payload = $this->provision(['modpack' => 'aged', 'java' => 'Java 99']);
        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
        Log::shouldHaveReceived('warning')->with('Pelican: ignoring unknown java image label', \Mockery::any())->once();

        $this->provision(['modpack' => 'aged', 'java' => 'Java 21']);
        Log::shouldHaveReceived('warning')->with('Pelican: ignoring unknown java image label', \Mockery::any())->once();
    }

    public function test_invalid_slug_is_ignored_with_a_warning(): void
    {
        Log::spy();

        $invalid = ['bad slug!', '../etc', '.', '..', '-x', '.hidden', str_repeat('a', 65), "aged\n"];
        foreach ($invalid as $slug) {
            $payload = $this->provision(['modpack' => $slug]);
            $this->assertSame('VANILLA', $payload['environment']['TYPE'], $slug);
            $this->assertSame('', $payload['environment']['MODRINTH_MODPACK'], $slug);
        }

        Log::shouldHaveReceived('warning')->with('Pelican: ignoring invalid modpack slug', \Mockery::any())->times(count($invalid));
    }

    public function test_valid_slugs_are_applied(): void
    {
        foreach (['aged', 'a', '1.2-x_y', str_repeat('a', 64)] as $slug) {
            $payload = $this->provision(['modpack' => $slug]);
            $this->assertSame($slug, $payload['environment']['MODRINTH_MODPACK']);
            Service::query()->delete();
        }
    }

    public function test_invalid_slug_is_rejected_at_checkout(): void
    {
        $this->checkoutPage(['modpack' => 'aged'])->set('checkoutConfig.modpack', 'bad slug!')->call('checkout')->assertHasErrors('checkoutConfig.modpack');

        $this->checkoutPage(['modpack' => 'aged'])->set('checkoutConfig.java', 'Java 99')->call('checkout')->assertHasErrors('checkoutConfig.java');
    }

    public function test_crafted_url_values_do_not_reach_the_payload(): void
    {
        $crafted = ['memory' => '99999', 'TYPE' => 'FORGE', 'egg_id' => '9', 'docker_image' => 'evil', 'MODRINTH_MODPACK' => 'x'];

        $this->checkoutPage($crafted)->call('checkout');
        $this->assertSame([], $this->savedCheckoutConfig());

        Cart::query()->delete();
        $this->checkoutPage($crafted + ['modpack' => 'aged'])->call('checkout');
        $config = $this->savedCheckoutConfig();
        $this->assertSame(['modpack', 'java'], array_keys($config));

        $payload = $this->provision($config);
        $this->assertSame(2048, $payload['limits']['memory']);
        $this->assertSame('5', $payload['egg']);
        $this->assertSame('MODRINTH', $payload['environment']['TYPE']);
        $this->assertSame('aged', $payload['environment']['MODRINTH_MODPACK']);
        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
    }

    public function test_other_properties_keep_their_current_behaviour(): void
    {
        $payload = $this->provision(['modpack' => 'aged', 'java' => 'Java 17', 'memory' => '99999']);

        $this->assertSame(99999, $payload['limits']['memory'], 'unrelated properties keep working as before');
        $this->assertSame(self::IMAGES['Java 17'], $payload['docker_image']);
    }

    public function test_egg_lookup_is_cached(): void
    {
        $product = $this->product->product;
        $this->requests = [];

        ExtensionHelper::getCheckoutConfig($product, ['modpack' => 'aged']);
        ExtensionHelper::getCheckoutConfig($product, ['modpack' => 'aged']);
        ExtensionHelper::getCheckoutConfig($product, []);

        $this->assertCount(1, array_filter($this->requests, fn (Request $r) => str_contains($r->url(), '/eggs/5')));
    }

    public function test_field_definitions(): void
    {
        $fields = collect(ExtensionHelper::getCheckoutConfig($this->product->product, ['modpack' => 'aged']))->keyBy('name');

        $this->assertSame(['modpack', 'java'], $fields->keys()->all());
        $this->assertFalse($fields['modpack']['required']);
        $this->assertSame(array_combine(array_keys(self::IMAGES), array_keys(self::IMAGES)), $fields['java']['options']);
        $this->assertSame('Java 25', $fields['java']['default']);
        $this->assertSame('Modrinth modpack', $fields['modpack']['label']);

        app()->setLocale('de');
        Once::flush();
        $this->assertSame('Java-Version', collect(ExtensionHelper::getCheckoutConfig($this->product->product, ['modpack' => 'aged']))->firstWhere('name', 'java')['label']);
    }

    public function test_map_link_declares_map_version_and_java(): void
    {
        $config = fn (array $values) => ExtensionHelper::getCheckoutConfig($this->product->product, $values);

        $this->assertSame([], $config(['map' => '']));
        $this->assertSame([], $config(['map' => [self::WORLD]]));
        $this->assertSame([], $config(['version' => '1.20.1', 'java' => 'Java 21']));

        $fields = collect($config(['map' => self::WORLD]))->keyBy('name');
        $this->assertSame(['map' => 'text', 'version' => 'text', 'java' => 'select'], $fields->pluck('type', 'name')->all());
        $this->assertTrue($fields['map']['required']);
        $this->assertTrue($fields['version']['required']);
        $this->assertSame('', $fields['map']['default']);
        $this->assertSame('', $fields['version']['default']);
        $this->assertSame('Java 25', $fields['java']['default']);
        $this->assertSame('World download', $fields['map']['label']);
        $this->assertSame('Minecraft version', $fields['version']['label']);
    }

    public function test_map_url_prefills_the_fields_and_they_reach_the_service(): void
    {
        $component = $this->checkoutPage(['map' => self::WORLD, 'version' => '1.20.1', 'java' => 'Java 17']);
        $component->assertSet('checkoutConfig.map', self::WORLD)->assertSet('checkoutConfig.version', '1.20.1')->assertSet('checkoutConfig.java', 'Java 17');
        $component->call('checkout')->assertHasNoErrors();

        $this->assertSame(['map' => self::WORLD, 'version' => '1.20.1', 'java' => 'Java 17'], $this->savedCheckoutConfig());
    }

    public function test_create_server_sends_the_map_version_and_java_image(): void
    {
        $this->eggHasWorld = true;

        foreach ([[self::WORLD, '1.20.1'], ['https://example.com/w%C3%B6rld.zip', '26.3']] as [$map, $version]) {
            $payload = $this->provision(['map' => $map, 'version' => $version, 'java' => 'Java 17']);
            $this->assertSame(['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => $version, 'WORLD' => $map], $payload['environment']);
            $this->assertSame(self::IMAGES['Java 17'], $payload['docker_image']);
        }
    }

    public function test_version_without_a_map_is_ignored(): void
    {
        $this->eggHasWorld = true;

        $payload = $this->provision(['version' => '1.20.1', 'java' => 'Java 17']);
        $this->assertSame(['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => 'LATEST', 'WORLD' => ''], $payload['environment']);
        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
    }

    public function test_map_keeps_its_fields_while_pelican_is_down(): void
    {
        $this->eggDown = true;

        $this->assertSame(['map', 'version'], array_column(ExtensionHelper::getCheckoutConfig($this->product->product, ['map' => self::WORLD]), 'name'));
        $this->checkoutPage(['map' => self::WORLD, 'version' => '1.20.1', 'java' => 'Java 17'])->call('checkout')->assertHasNoErrors();
        $config = $this->savedCheckoutConfig();
        $this->assertSame(['map' => self::WORLD, 'version' => '1.20.1'], $config);

        $this->eggDown = false;
        $this->eggHasWorld = true;
        $payload = $this->provision($config);
        $this->assertSame(['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => '1.20.1', 'WORLD' => self::WORLD], $payload['environment']);
        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
    }

    public function test_invalid_map_or_version_is_rejected_at_checkout(): void
    {
        $this->assertSame(256, strlen(self::tooLongMap()));

        foreach ([...self::INVALID_MAPS, self::tooLongMap()] as $map) {
            $this->checkoutPage(['map' => self::WORLD, 'version' => '1.20.1'])->set('checkoutConfig.map', $map)->call('checkout')->assertHasErrors('checkoutConfig.map');
        }
        foreach (self::INVALID_VERSIONS as $version) {
            $this->checkoutPage(['map' => self::WORLD, 'version' => $version])->call('checkout')->assertHasErrors('checkoutConfig.version');
        }
        $this->assertSame(0, Cart::count());

        $this->checkoutPage(['map' => substr(self::tooLongMap(), 0, 255), 'version' => '26.3'])->call('checkout')->assertHasNoErrors();
        $this->checkoutPage(['map' => 'https://example.com/w%C3%B6rld.zip', 'version' => '26.3'])->call('checkout')->assertHasNoErrors();
    }

    public function test_invalid_map_or_version_is_ignored_with_a_warning(): void
    {
        $this->eggHasWorld = true;
        Log::spy();

        $cases = [];
        foreach ([...self::INVALID_MAPS, self::tooLongMap()] as $map) {
            $cases[] = ['map' => $map, 'version' => '1.20.1', 'java' => 'Java 17'];
        }
        foreach (self::INVALID_VERSIONS as $version) {
            $cases[] = ['map' => self::WORLD, 'version' => $version, 'java' => 'Java 17'];
        }
        foreach ($cases as $properties) {
            $payload = $this->provision($properties);
            $this->assertSame(['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => 'LATEST', 'WORLD' => ''], $payload['environment'], json_encode($properties));
            $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
        }

        Log::shouldHaveReceived('warning')->with('Pelican: ignoring invalid map or version', \Mockery::any())->times(count($cases));
    }

    public function test_egg_without_world_skips_the_map_with_a_warning(): void
    {
        Log::spy();

        $payload = $this->provision(['map' => self::WORLD, 'version' => '1.20.1', 'java' => 'Java 17']);
        $this->assertSame(['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => 'LATEST'], $payload['environment']);
        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);

        Log::shouldHaveReceived('warning')->with('Pelican: ignoring map because the egg has no WORLD variable', \Mockery::any())->once();
    }

    public function test_modpack_wins_over_map(): void
    {
        $this->checkoutPage(['modpack' => 'aged', 'map' => self::WORLD, 'version' => '1.20.1'])->call('checkout')->assertHasNoErrors();
        $this->assertSame(['modpack', 'java'], array_keys($this->savedCheckoutConfig()));

        $this->eggHasWorld = true;
        $payload = $this->provision(['modpack' => 'aged', 'map' => self::WORLD, 'version' => '1.20.1', 'java' => 'Java 21']);
        $this->assertSame(['TYPE' => 'MODRINTH', 'MODRINTH_MODPACK' => 'aged', 'VERSION' => 'LATEST', 'WORLD' => ''], $payload['environment']);
        $this->assertSame(self::IMAGES['Java 21'], $payload['docker_image']);
    }

    public function test_crafted_map_url_values_do_not_reach_the_payload(): void
    {
        $this->eggHasWorld = true;
        $crafted = ['memory' => '99999', 'TYPE' => 'FORGE', 'VERSION' => '1.7.10', 'WORLD' => 'https://evil.test/x.zip', 'egg_id' => '9', 'docker_image' => 'evil'];

        $this->checkoutPage($crafted + ['map' => self::WORLD, 'version' => '1.20.1'])->call('checkout');
        $config = $this->savedCheckoutConfig();
        $this->assertSame(['map', 'version', 'java'], array_keys($config));

        $payload = $this->provision($config);
        $this->assertSame(2048, $payload['limits']['memory']);
        $this->assertSame('5', $payload['egg']);
        $this->assertSame(['TYPE' => 'VANILLA', 'MODRINTH_MODPACK' => '', 'VERSION' => '1.20.1', 'WORLD' => self::WORLD], $payload['environment']);
        $this->assertSame(self::IMAGES['Java 25'], $payload['docker_image']);
    }
}
