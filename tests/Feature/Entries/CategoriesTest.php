<?php

namespace Tests\Feature\Entries;

use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\UsesBrowserSession;
use Tests\TestCase;

final class CategoriesTest extends TestCase
{
    use RefreshDatabase, UsesBrowserSession;

    public function test_two_verified_users_share_the_complete_predefined_catalog(): void
    {
        $this->signIn($this->createUser('first@example.test'));
        $catalog = $this->getJson('/api/categories')->assertOk()->assertJsonCount(11, 'data')->json('data');

        $expected = [
            'Salary' => 'income',
            'Self-employment' => 'income',
            'Investment income' => 'income',
            'Other income' => 'income',
            'Housing' => 'expense',
            'Food' => 'expense',
            'Transport' => 'expense',
            'Health' => 'expense',
            'Education' => 'expense',
            'Leisure' => 'expense',
            'Other expenses' => 'expense',
        ];
        $this->assertEquals($expected, array_column($catalog, 'type', 'name'));
        $this->assertSame(['predefined'], array_values(array_unique(array_column($catalog, 'origin'))));
        $this->assertCount(11, array_unique(array_column($catalog, 'id')));

        $this->signIn($this->createUser('second@example.test'));
        $this->getJson('/api/categories')->assertOk()->assertExactJson(['data' => $catalog]);
    }

    public function test_each_user_can_create_and_reload_only_their_own_custom_categories(): void
    {
        $first = $this->createUser('first@example.test');
        $second = $this->createUser('second@example.test');

        $this->signIn($first);
        $catalog = $this->getJson('/api/categories')->assertOk()->json('data');
        $income = $this->createCategory('Freelance', 'income');

        $this->signIn($second);
        $this->getJson('/api/categories?user_id='.$first->getKey())->assertOk()->assertExactJson(['data' => $catalog]);
        $this->postJson('/api/categories', ['name' => 'Injected category', 'type' => 'expense', 'user_id' => $first->getKey()])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $expense = $this->createCategory('Cycling', 'expense');
        $this->getJson('/api/categories')->assertOk()->assertExactJson(['data' => [$expense, ...$catalog]]);

        $this->signIn($first);
        $this->getJson('/api/categories')->assertOk()->assertExactJson(['data' => [$income, ...$catalog]]);
        $this->assertDatabaseHas('categories', ['id' => $income['id'], 'user_id' => $first->getKey()]);
        $this->assertDatabaseHas('categories', ['id' => $expense['id'], 'user_id' => $second->getKey()]);
        $this->assertDatabaseCount('categories', 13);
    }

    public function test_invalid_names_and_types_cannot_create_categories(): void
    {
        $this->signIn($this->createUser('verified@example.test'));

        $this->postJson('/api/categories', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'type']);
        foreach (['  ', str_repeat('a', 256), ['name']] as $name) {
            $this->postJson('/api/categories', ['name' => $name, 'type' => 'income'])
                ->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        foreach (['transfer', [], null] as $type) {
            $this->postJson('/api/categories', ['name' => 'Cycling', 'type' => $type])
                ->assertUnprocessable()->assertJsonValidationErrors('type');
        }

        $this->assertDatabaseCount('categories', 11);
    }

    public function test_guests_and_unverified_users_cannot_list_or_create_categories(): void
    {
        $payload = ['name' => 'Cycling', 'type' => 'expense'];

        $this->get('/api/categories')->assertUnauthorized();
        $this->post('/api/categories', $payload)->assertUnauthorized();

        $this->signIn($this->createUser('unverified@example.test', verified: false));

        $this->get('/api/categories')->assertForbidden();
        $this->post('/api/categories', $payload)->assertForbidden();
        $this->assertDatabaseCount('categories', 11);
    }

    public function test_each_owner_can_rename_and_reload_only_their_custom_category(): void
    {
        $first = $this->createUser('first@example.test');
        $second = $this->createUser('second@example.test');
        $this->signIn($first);
        $predefined = $this->getJson('/api/categories')->assertOk()->json('data');
        $firstCategory = $this->createCategory('First cat', 'income');
        $firstUrl = '/api/categories/'.$firstCategory['id'];

        $this->signIn($second);
        $secondCategory = $this->createCategory('Second cat', 'expense');
        $secondUrl = '/api/categories/'.$secondCategory['id'];

        $this->getJson($firstUrl)->assertNotFound()->assertJsonMissingPath('data');
        $this->patchJson($firstUrl, ['name' => 'Injected rename'])->assertNotFound()->assertJsonMissingPath('data');
        $this->getJson($secondUrl)->assertOk()->assertExactJson(['data' => $secondCategory]);
        $secondCategory['name'] = 'Second renamed';
        $this->patchJson($secondUrl, ['name' => $secondCategory['name']])
            ->assertOk()->assertExactJson(['data' => $secondCategory]);

        $this->signIn($first);
        $this->getJson($secondUrl)->assertNotFound()->assertJsonMissingPath('data');
        $this->patchJson($secondUrl, ['name' => 'Hijacked'])->assertNotFound();
        $this->getJson($firstUrl)->assertOk()->assertExactJson(['data' => $firstCategory]);
        $firstCategory['name'] = 'First renamed';
        $this->patchJson($firstUrl, ['name' => $firstCategory['name']])
            ->assertOk()->assertExactJson(['data' => $firstCategory]);
        $this->patchJson($firstUrl, ['name' => $firstCategory['name']])
            ->assertOk()->assertExactJson(['data' => $firstCategory]);
        $this->getJson($firstUrl)->assertOk()->assertExactJson(['data' => $firstCategory]);
        $this->getJson('/api/categories')->assertOk()->assertExactJson(['data' => [$firstCategory, ...$predefined]]);
        $this->assertDatabaseHas('categories', [
            'id' => $firstCategory['id'], 'user_id' => $first->getKey(), 'name' => 'First renamed', 'type' => 'income',
        ]);

        $this->signIn($second);
        $this->getJson('/api/categories')->assertOk()->assertExactJson(['data' => [$secondCategory, ...$predefined]]);
    }

    public function test_rename_rejects_invalid_names_type_changes_owner_changes_and_predefined_categories(): void
    {
        $owner = $this->createUser('first@example.test');
        $other = $this->createUser('second@example.test');
        $this->signIn($owner);
        $catalog = $this->getJson('/api/categories')->assertOk()->json('data');
        $category = $this->createCategory('Personal category', 'income');
        $url = '/api/categories/'.$category['id'];

        foreach ([[], ['name' => ['Invalid']], ['name' => '  '], ['name' => str_repeat('a', 256)]] as $payload) {
            $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('name');
        }

        $this->patchJson($url, ['name' => 'Changed', 'type' => 'expense', 'user_id' => $other->getKey()])
            ->assertUnprocessable()->assertJsonValidationErrors(['type', 'user_id']);
        $this->getJson($url)->assertOk()->assertExactJson(['data' => $category]);

        $predefinedUrl = '/api/categories/'.$catalog[0]['id'];
        $this->getJson($predefinedUrl)->assertNotFound();
        $this->patchJson($predefinedUrl, ['name' => 'Changed'])->assertNotFound();

        $this->signIn($other);
        $this->getJson('/api/categories')->assertOk()->assertExactJson(['data' => $catalog]);
    }

    public function test_category_detail_and_rename_require_a_verified_session(): void
    {
        $user = $this->createUser('unverified@example.test', verified: false);
        $url = '/api/categories/1';
        $this->get($url)->assertUnauthorized();
        $this->patch($url, ['name' => 'Changed'])->assertUnauthorized();

        $this->signIn($user);
        $this->get($url)->assertForbidden();
        $this->patch($url, ['name' => 'Changed'])->assertForbidden();
    }

    public function test_each_user_can_delete_only_their_own_unused_custom_category(): void
    {
        $first = $this->createUser('first@example.test');
        $second = $this->createUser('second@example.test');
        $this->signIn($first);
        $catalog = $this->getJson('/api/categories')->assertOk()->json('data');
        $firstCategory = $this->createCategory('First category', 'income');
        $firstUrl = '/api/categories/'.$firstCategory['id'];

        $this->signIn($second);
        $secondCategory = $this->createCategory('Second category', 'expense');
        $secondUrl = '/api/categories/'.$secondCategory['id'];
        $this->deleteJson($firstUrl, ['confirmed' => true])->assertNotFound()->assertJsonMissingPath('data');
        $this->deleteJson('/api/categories/'.$catalog[0]['id'], ['confirmed' => true])->assertNotFound();
        $this->deleteJson($secondUrl, ['confirmed' => true])->assertNoContent();
        $this->deleteJson($secondUrl, ['confirmed' => true])->assertNotFound();
        $this->getJson($secondUrl)->assertNotFound();
        $this->getJson('/api/categories')->assertOk()->assertExactJson(['data' => $catalog]);

        $this->signIn($first);
        $this->getJson($firstUrl)->assertOk()->assertExactJson(['data' => $firstCategory]);
        $this->deleteJson($firstUrl, ['confirmed' => true])->assertNoContent();
        $this->getJson($firstUrl)->assertNotFound();
        $this->getJson('/api/categories')->assertOk()->assertExactJson(['data' => $catalog]);
        $this->assertDatabaseCount('categories', 11);
    }

    public function test_an_owned_category_requires_explicit_confirmation_before_deletion(): void
    {
        $this->signIn($this->createUser('verified@example.test'));
        $category = $this->createCategory('Keep this category', 'expense');
        $url = '/api/categories/'.$category['id'];

        foreach ([[], ['confirmed' => false], ['confirmed' => 'true'], ['confirmed' => 1], ['confirmed' => null]] as $payload) {
            $this->deleteJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        }

        $this->getJson($url)->assertOk()->assertExactJson(['data' => $category]);
        $this->assertDatabaseCount('categories', 12);
    }

    public function test_category_deletion_requires_a_verified_session(): void
    {
        $this->deleteJson('/api/categories/1', ['confirmed' => true])->assertUnauthorized();

        $owner = $this->createUser('verified@example.test');
        $this->signIn($owner);
        $category = $this->createCategory('Private category', 'expense');
        $url = '/api/categories/'.$category['id'];

        $this->signIn($this->createUser('unverified@example.test', verified: false));
        $this->deleteJson($url, ['confirmed' => true])->assertForbidden();

        $this->signIn($owner);
        $this->getJson($url)->assertOk()->assertExactJson(['data' => $category]);
    }

    private function createCategory(string $name, string $type): array
    {
        $response = $this->postJson('/api/categories', compact('name', 'type'))->assertCreated();
        $category = ['id' => $response->json('data.id'), 'name' => $name, 'type' => $type, 'origin' => 'custom'];
        $response->assertExactJson(['data' => $category]);

        return $category;
    }

    private function signIn(User $user): void
    {
        $this->signInBrowser($user, 'test-only passphrase');

        if ($user->hasVerifiedEmail()) {
            $context = $this->getJson('/api/categories')->assertOk()->headers->get('X-Session-Context');
            $this->withHeader('X-Session-Context', $context);
        }
    }

    private function createUser(string $email, bool $verified = true): User
    {
        $user = new User(['email' => $email, 'password' => Hash::make('test-only passphrase')]);
        $user->email_verified_at = $verified ? now() : null;
        $user->save();

        return $user;
    }
}
