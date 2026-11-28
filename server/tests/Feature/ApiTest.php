<?php

namespace Tests\Feature;

use App\Models\Amendment;
use App\Models\Assembly;
use App\Models\Document;
use App\Models\Support;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use MiladRahimi\Jwt\Cryptography\Algorithms\Hmac\HS256;
use MiladRahimi\Jwt\Cryptography\Keys\HmacKey;
use MiladRahimi\Jwt\Generator;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase;

    private const JWT_SECRET = 'test-secret-that-is-at-least-32-characters-long';

    private const FRONTEND_URL = 'https://esmenes.test';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'esmenes.jwt_secret' => self::JWT_SECRET,
            'esmenes.frontend_url' => self::FRONTEND_URL,
        ]);
    }

    public function test_sso_login_creates_the_user_and_redirects_with_a_working_token(): void
    {
        $jwt = $this->ssoToken([
            'DNI' => '12345678Z',
            'email' => 'militant@example.com',
            'nom' => 'Joana',
            'cognoms' => 'Garcia',
            'comarca' => 'Safor',
        ]);

        $response = $this->get('/api/user/login?token='.$jwt);

        $response->assertRedirectContains(self::FRONTEND_URL.'/login?token=');
        $user = User::where('DNI', '12345678Z')->firstOrFail();
        $this->assertSame('Joana', $user->name);
        $this->assertSame('Garcia', $user->last_name);
        $this->assertSame('Safor', $user->data('comarca'));

        $this->withToken($this->tokenFromRedirect($response->headers->get('Location')))
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('DNI', '12345678Z')
            ->assertJsonPath('data.comarca', 'Safor')
            ->assertJsonMissingPath('password');
    }

    public function test_sso_login_updates_the_data_of_an_existing_user(): void
    {
        $user = User::factory()->withData(['comarca' => 'Safor'])->create(['DNI' => '12345678Z']);
        $user->createToken('Esmenes');

        $jwt = $this->ssoToken([
            'DNI' => '12345678Z',
            'email' => $user->email,
            'nom' => $user->name,
            'cognoms' => $user->last_name,
            'comarca' => 'Horta Sud',
        ]);

        $this->get('/api/user/login?token='.$jwt)
            ->assertRedirectContains(self::FRONTEND_URL.'/login?token=');

        $this->assertSame(1, User::count());
        $this->assertSame('Horta Sud', $user->fresh()->data('comarca'));
    }

    public function test_sso_login_works_for_an_existing_user_without_tokens(): void
    {
        $user = User::factory()->create(['DNI' => '12345678Z']);

        $jwt = $this->ssoToken([
            'DNI' => '12345678Z',
            'email' => $user->email,
            'nom' => $user->name,
            'cognoms' => $user->last_name,
        ]);

        $response = $this->get('/api/user/login?token='.$jwt);
        $response->assertRedirectContains(self::FRONTEND_URL.'/login?token=');

        $this->withToken($this->tokenFromRedirect($response->headers->get('Location')))
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    public function test_sso_login_rejects_a_token_signed_with_another_secret(): void
    {
        $generator = new Generator(new HS256(new HmacKey(str_repeat('x', 32))));
        $jwt = $generator->generate(['DNI' => '12345678Z']);

        $this->get('/api/user/login?token='.$jwt)->assertServerError();

        $this->assertSame(0, User::count());
    }

    public function test_autologin(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['autologin' => 'abcdefghijklmnopqrstuvwxyz123456'])->save();

        $response = $this->get('/api/user/auto/abcdefghijklmnopqrstuvwxyz123456');
        $response->assertRedirectContains(self::FRONTEND_URL.'/login?token=');

        $this->withToken($this->tokenFromRedirect($response->headers->get('Location')))
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $user->id);

        $this->get('/api/user/auto/invalid')
            ->assertUnauthorized()
            ->assertJson(['error' => 'Invalid token']);
    }

    public function test_api_routes_require_authentication(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
        $this->get('/api/assemblies')->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_assemblies_only_lists_published_assemblies_the_user_can_attend(): void
    {
        $user = $this->member();
        $visible = $this->assembly(['ref' => 'visible', 'filter' => json_encode(['comarca' => 'Safor'])]);
        $this->assembly(['ref' => 'other-region', 'filter' => json_encode(['comarca' => 'Horta Sud'])]);
        $this->assembly(['ref' => 'unpublished', 'published' => false]);

        $response = $this->actingAs($user)->getJson('/api/assemblies')->assertOk();

        $this->assertSame([$visible->ref], collect($response->json())->pluck('ref')->values()->all());
    }

    public function test_assembly_details(): void
    {
        $user = $this->member(['executiva_comarcal_compromis' => true]);
        $assembly = $this->assembly([
            'amendment_deadline' => now()->addDay(),
            'support_deadline' => now()->subDay(),
        ]);

        $this->actingAs($user)->getJson("/api/assembly/{$assembly->ref}")
            ->assertOk()
            ->assertJson([
                'ref' => $assembly->ref,
                'is_spokesperson' => true,
                'amendments_open' => true,
                'supports_open' => false,
            ]);
    }

    public function test_users_cannot_access_assemblies_they_cannot_attend(): void
    {
        $user = $this->member();
        $assembly = $this->assembly(['filter' => json_encode(['comarca' => 'Horta Sud'])]);

        $this->actingAs($user)->getJson("/api/assembly/{$assembly->ref}")
            ->assertUnauthorized()
            ->assertJson(['message' => 'No tens accés a aquest document']);
    }

    public function test_submitting_amendments(): void
    {
        $user = $this->member(['executiva_comarcal_compromis' => true]);
        $assembly = $this->assembly();
        $document = $this->document($assembly);
        $url = "/api/assembly/{$assembly->ref}/amendments/{$document->ref}/new";

        $first = $this->actingAs($user)->postJson($url, [
            'article' => '1',
            'title' => 'Article 1',
            'type' => 'modification',
            'original' => 'Original text',
            'text' => 'Amended text',
            'justification' => 'Because',
        ])->assertCreated();

        $first->assertJson([
            'num' => 1,
            'article' => '1',
            'amended' => 'Amended text',
            'registered_by' => $user->fullName(),
            'registered_by_assembly' => null,
        ]);
        $this->assertSame(10, strlen($first->json('ref')));

        $this->actingAs($user)->postJson($url, [
            'article' => '2',
            'title' => 'Article 2',
            'type' => 'addition',
            'text' => 'New text',
            'justification' => 'Because',
            'registered_by_assembly' => true,
        ])->assertCreated()->assertJson(['num' => 2, 'registered_by_assembly' => 'Safor']);
    }

    public function test_amendment_validation_and_authorization(): void
    {
        $user = $this->member(['executiva_comarcal_compromis' => false]);
        $assembly = $this->assembly();
        $document = $this->document($assembly);
        $url = "/api/assembly/{$assembly->ref}/amendments/{$document->ref}/new";

        $this->actingAs($user)->postJson($url, ['type' => 'deletion'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['original', 'justification']);

        $valid = ['article' => '1', 'title' => 'T', 'type' => 'deletion', 'original' => 'O', 'justification' => 'J'];

        // Only regional spokespeople may register amendments on behalf of their assembly
        $this->actingAs($user)->postJson($url, $valid + ['registered_by_assembly' => true])->assertForbidden();

        $assembly->forceFill(['amendment_deadline' => now()->subMinute()])->save();
        $this->actingAs($user)->postJson($url, $valid)->assertForbidden();
    }

    public function test_listing_amendments_groups_them_by_article_and_hides_hidden_ones(): void
    {
        $user = $this->member();
        $assembly = $this->assembly();
        $document = $this->document($assembly);
        $a = $this->amendment($document, $user, ['article' => '1', 'num' => 1]);
        $b = $this->amendment($document, $user, ['article' => '1', 'num' => 2]);
        $c = $this->amendment($document, $user, ['article' => '3', 'num' => 3]);
        $this->amendment($document, $user, ['article' => '3', 'num' => 4, 'hidden' => true]);
        Support::forceCreate(['user_id' => $user->id, 'amendment_id' => $a->id]);
        Support::forceCreate(['user_id' => User::factory()->create()->id, 'amendment_id' => $b->id]);

        $response = $this->actingAs($user)
            ->getJson("/api/assembly/{$assembly->ref}/amendments/{$document->ref}")
            ->assertOk();

        $this->assertEqualsCanonicalizing(['1', '3'], array_map('strval', array_keys($response->json())));
        $this->assertSame([$a->ref, $b->ref], collect($response->json('1'))->pluck('ref')->all());
        $this->assertSame([$c->ref], collect($response->json('3'))->pluck('ref')->all());
        // Only the current user's supports are loaded
        $this->assertCount(1, $response->json('1.0.supports'));
        $this->assertCount(0, $response->json('1.1.supports'));
    }

    public function test_amendment_details_only_expose_supporters_names(): void
    {
        $user = $this->member();
        $assembly = $this->assembly();
        $document = $this->document($assembly);
        $amendment = $this->amendment($document, $user);
        $supporter = User::factory()->create();
        Support::forceCreate(['user_id' => $supporter->id, 'amendment_id' => $amendment->id]);

        $response = $this->actingAs($user)
            ->getJson("/api/assembly/{$assembly->ref}/amendment/{$amendment->ref}")
            ->assertOk()
            ->assertJsonPath('document.ref', $document->ref)
            ->assertJsonPath('document.assembly.ref', $assembly->ref)
            ->assertJsonPath('registered_by', $user->fullName())
            ->assertJsonPath('supports.0.user', [
                'id' => $supporter->id,
                'name' => $supporter->name,
                'last_name' => $supporter->last_name,
            ]);

        $this->assertArrayNotHasKey('email', $response->json('user'));
    }

    public function test_hidden_amendments_cannot_be_viewed(): void
    {
        $user = $this->member();
        $assembly = $this->assembly();
        $amendment = $this->amendment($this->document($assembly), $user, ['hidden' => true]);

        $this->actingAs($user)
            ->getJson("/api/assembly/{$assembly->ref}/amendment/{$amendment->ref}")
            ->assertNotFound();
    }

    public function test_supporting_an_amendment(): void
    {
        $user = $this->member();
        $assembly = $this->assembly();
        $amendment = $this->amendment($this->document($assembly), User::factory()->create());
        $url = "/api/assembly/{$assembly->ref}/amendment/{$amendment->ref}/support";

        $this->actingAs($user)->postJson($url)
            ->assertCreated()
            ->assertJson(['user_id' => $user->id, 'amendment_id' => $amendment->id]);

        // Users cannot support the same amendment twice
        $this->actingAs($user)->postJson($url)->assertForbidden();
        $this->assertSame(1, $amendment->supports()->count());

        // Supports are closed after the deadline
        $assembly->forceFill(['support_deadline' => now()->subMinute()])->save();
        $this->actingAs(User::factory()->withData(['comarca' => 'Safor'])->create())
            ->postJson($url)
            ->assertForbidden();
    }

    private function ssoToken(array $claims): string
    {
        return (new Generator(new HS256(new HmacKey(self::JWT_SECRET))))->generate($claims);
    }

    private function tokenFromRedirect(string $location): string
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query['token'];
    }

    private function member(array $data = []): User
    {
        return User::factory()->withData($data + ['comarca' => 'Safor'])->create();
    }

    private function assembly(array $attributes = []): Assembly
    {
        return Assembly::forceCreate($attributes + [
            'ref' => 'assemblea-'.fake()->unique()->numberBetween(1, 99999),
            'name' => 'Assemblea',
            'filter' => null,
            'amendment_deadline' => now()->addWeek(),
            'support_deadline' => now()->addWeeks(2),
            'published' => true,
        ]);
    }

    private function document(Assembly $assembly): Document
    {
        return Document::forceCreate([
            'assembly_id' => $assembly->id,
            'ref' => 'doc-'.fake()->unique()->numberBetween(1, 99999),
            'name' => 'Ponència',
        ]);
    }

    private function amendment(Document $document, User $user, array $attributes = []): Amendment
    {
        return Amendment::forceCreate($attributes + [
            'document_id' => $document->id,
            'user_id' => $user->id,
            'num' => 1,
            'article' => '1',
            'title' => 'Article 1',
            'type' => 'modification',
            'original' => 'Original',
            'amended' => 'Amended',
            'justification' => 'Because',
        ]);
    }
}
