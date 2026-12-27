<?php

namespace Tests\Unit;

use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\Model\BSONDocument;
use PHPUnit\Framework\TestCase;
use User;

/**
 * Entrada, alta y grupos de un usuario, con colecciones en memoria en lugar de MongoDB.
 */
class UserAuthenticationTest extends TestCase
{
    private mixed $savedM;
    private object $users;
    private object $groups;

    protected function setUp(): void
    {
        $this->savedM = $GLOBALS['m'] ?? null;
        $this->users = new class {
            /** @var list<BSONDocument> */
            public array $docs = [];
            public array $updates = [];
            public function insertOne($doc): void
            {
                $this->docs[] = new BSONDocument($doc);
            }
            public function findOne($filter): ?BSONDocument
            {
                foreach ($this->docs as $doc) {
                    foreach ($filter as $field => $value) {
                        $ok = $value instanceof Regex
                            ? preg_match('/' . $value->getPattern() . '/' . $value->getFlags(), $doc[$field]) === 1
                            : $doc[$field] == $value;
                        if (!$ok) {
                            continue 2;
                        }
                    }
                    return $doc;
                }
                return null;
            }
            public function updateOne(...$args): void
            {
                $this->updates[] = $args;
            }
        };
        $this->groups = new class {
            public array $filters = [];
            public function find($filter, $options = []): array
            {
                $this->filters[] = $filter;
                return [['name' => 'admins']];
            }
        };
        $GLOBALS['m'] = (object) [
            $GLOBALS['config']['sitedb'] => (object) ['users' => $this->users, 'usersgroups' => $this->groups],
        ];
    }

    protected function tearDown(): void
    {
        $GLOBALS['m'] = $this->savedM;
    }

    public function testCreateHashesThePassword(): void
    {
        $user = User::create(['username' => 'Ana@Ejemplo.MX', 'password' => 'clave-de-prueba']);

        $stored = $this->users->docs[0];
        $this->assertSame('ana@ejemplo.mx', $stored['username']);
        $this->assertNotSame('clave-de-prueba', $stored['password']);
        $this->assertTrue(nfPasswordVerify('clave-de-prueba', $stored['password']));
        $this->assertSame((string) $stored['_id'], $user->info['_id']);
    }

    public function testAuthenticate(): void
    {
        User::create(['username' => 'ana@ejemplo.mx', 'password' => 'clave-de-prueba']);

        $this->assertTrue(User::authenticate('ANA@ejemplo.mx', 'clave-de-prueba')?->isLoggedIn());
        $this->assertNull(User::authenticate('ana@ejemplo.mx', 'otra'));
        $this->assertNull(User::authenticate('ana@ejemploXmx', 'clave-de-prueba'), 'El punto se escapa en la expresión regular');
        $this->assertNull(User::authenticate(['$ne' => ''], 'clave-de-prueba'), 'Inyección NoSQL');
        $this->assertNull(User::authenticate('ana@ejemplo.mx', ''));
    }

    public function testGuestCannotSignIn(): void
    {
        User::create(['username' => 'guest', 'password' => 'clave-de-prueba']);

        $this->assertNull(User::authenticate('guest', 'clave-de-prueba'));
        $this->assertFalse((new User(['username' => 'guest']))->isLoggedIn());
    }

    public function testGroupsAreReadOnce(): void
    {
        $user = User::create(['username' => 'ana@ejemplo.mx', 'password' => 'clave-de-prueba']);

        $this->assertTrue($user->in('admins'));
        $this->assertFalse($user->in('developers'));
        $this->assertCount(1, $this->groups->filters);
        $this->assertEquals(['users' => new ObjectId($user->info['_id'])], $this->groups->filters[0]);
    }
}
