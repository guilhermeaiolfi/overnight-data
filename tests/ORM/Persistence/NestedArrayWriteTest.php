<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RelationSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class NestedArrayWriteTest extends TestCase
{
	#[TestWith([['bio' => 'New']])]
	#[TestWith([['id' => 1, 'bio' => 'New']])]
	#[TestWith([null])]
	public function testNestedArrayUpdateRequiresAnExplicitRelationOperation(?array $profile): void
	{
		[$db, $registry] = $this->fixture();
		$session = new Session($db, $registry);
		$users = $registry->getCollection('users');

		try {
			$session->update(['profile' => $profile], $users)->identity(1);
			$session->flush();
			self::fail('Expected the nested relation to be rejected at admission.');
		} catch (InvalidArgumentException $failure) {
			self::assertStringContainsString('users.profile', $failure->getMessage());
		}

		self::assertTrue($session->flush());
		self::assertSame('Old', $db->fetchOne('SELECT bio FROM profiles WHERE user_id = 1')['bio']);
	}

	public function testCreateReusesDtoDiscoveryForNestedChildren(): void
	{
		[$db, $registry] = $this->fixture();
		$session = new Session($db, $registry);
		$user = $session->create([
			'profile' => ['bio' => 'New'],
			'notes' => [
				['text' => 'First', 'replies' => [['text' => 'Nested']]],
				['text' => 'Second'],
			],
			'preferences' => ['theme' => 'dark'],
		], $registry->getCollection('users'))->identity(2);

		self::assertTrue($session->flush());
		self::assertSame(2, $user->key()->getValue());
		self::assertSame(['text' => 'Nested'], $db->fetchOne("SELECT replies.text FROM replies JOIN notes ON notes.id = replies.note_id WHERE notes.user_id = 2 AND notes.text = 'First'"));
		self::assertSame(['settings' => '{"theme":"dark"}'], $db->fetchOne('SELECT settings FROM users WHERE id = 2'));
		self::assertSame(['bio' => 'New'], $db->fetchOne('SELECT bio FROM profiles WHERE user_id = 2'));
		self::assertSame([['text' => 'First'], ['text' => 'Second']], $db->fetchAll('SELECT text FROM notes WHERE user_id = 2 ORDER BY id'));
	}

	public function testReadOnlyAliasCannotOverwriteAWritableValue(): void
	{
		[$db, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$schema = new RepresentationSchema($users);
		$schema->addField(new FieldNode('name', $users, 'displayName'));
		$schema->addField(new FieldNode('label', $users, 'displayName', writable: false));
		$session = new Session($db, $registry);
		$session->update(['name' => 'Alice', 'label' => 'ALICE'], $schema)->identity(1);

		self::assertTrue($session->flush());
		self::assertSame(['nickname' => 'Alice'], $db->fetchOne('SELECT nickname FROM users WHERE id = 1'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testConflictingWritableAliasesRejectTheWholeGraph(bool $nested): void
	{
		[$db, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$target = $nested ? $registry->getCollection('profiles') : $users;
		$field = $nested ? 'bio' : 'displayName';
		$schema = new RepresentationSchema($target);
		$schema->addField(new FieldNode('first', $target, $field));
		$schema->addField(new FieldNode('second', $target, $field));
		$values = ['first' => null, 'second' => 'conflict'];
		if ($nested) {
			$child = $schema;
			$schema = new RepresentationSchema($users);
			$schema->addRelation(new RelationNode('profile', $users, 'profile', $child));
			$values = ['profile' => $values];
		}
		$session = new Session($db, $registry);

		try {
			$session->create($values, $schema)->identity(2);
			$session->flush();
			self::fail('One column cannot accept conflicting values.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("disagree on field '{$field}'", $error->getMessage());
		}
		self::assertNull($db->fetchOne('SELECT id FROM users WHERE id = 2'));
		self::assertNull($db->fetchOne('SELECT id FROM profiles WHERE user_id = 2'));
	}

	public function testCreateRespectsTheNestedProjectionAliases(): void
	{
		[$db, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$profiles = $registry->getCollection('profiles');
		$root = new RepresentationSchema($users);
		$child = new RepresentationSchema($profiles);
		$child->addField(new FieldNode('description', $profiles, 'bio'));
		$root->addRelation(new RelationNode('details', $users, 'profile', $child));
		$session = new Session($db, $registry);
		$session->create(['details' => ['description' => 'New']], $root)->identity(2);

		self::assertTrue($session->flush());
		self::assertSame(['bio' => 'New'], $db->fetchOne('SELECT bio FROM profiles WHERE user_id = 2'));
	}

	public function testCreateAllowsSingleManualRenameViaRelationSelection(): void
	{
		[$db, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$schema = new RepresentationSchema($users, [
			'details' => new RelationSelection('profile', ['description' => 'bio']),
		]);
		$session = new Session($db, $registry);
		$session->create(['details' => ['description' => 'ViaSelection']], $schema)->identity(2);

		self::assertTrue($session->flush());
		self::assertSame(['bio' => 'ViaSelection'], $db->fetchOne('SELECT bio FROM profiles WHERE user_id = 2'));
	}

	public function testWritableAdmissionRejectsDuplicateMappingsOfSameRelation(): void
	{
		[$db, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$session = new Session($db, $registry);

		foreach ([
			new RepresentationSchema($users, [
				'profile' => ['bio'],
				'details' => new RelationSelection('profile', ['bio']),
			]),
			new RepresentationSchema($users, [
				'first' => new RelationSelection('profile', ['bio']),
				'second' => new RelationSelection('profile', ['bio']),
			]),
		] as $schema) {
			try {
				$session->create(['first' => ['bio' => 'A'], 'second' => ['bio' => 'B']], $schema)->identity(2);
				self::fail('Duplicate relation mappings must be rejected for writes.');
			} catch (InvalidSchemaException $error) {
				self::assertStringContainsString("cannot map relation 'profile' more than once", $error->getMessage());
			}
		}

		self::assertNull($db->fetchOne('SELECT id FROM users WHERE id = 2'));
		self::assertNull($db->fetchOne('SELECT id FROM profiles WHERE user_id = 2'));
	}

	public function testCreateDoesNotInferAChildWriteFromAnAssignedPrimaryKey(): void
	{
		[$db, $registry] = $this->fixture();
		$session = new Session($db, $registry);
		$session->create(['profile' => ['id' => 1, 'bio' => 'New']], $registry->getCollection('users'))->identity(2);

		try {
			$session->flush();
			self::fail('Expected the existing DTO identity guard to reject the child.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString("Ambiguous identity on 'profiles'", $failure->getMessage());
		}

		self::assertSame([['id' => 1]], $db->fetchAll('SELECT id FROM users'));
		self::assertSame(['bio' => 'Old'], $db->fetchOne('SELECT bio FROM profiles WHERE user_id = 1'));
	}

	public function testConfirmedJsonReplacesAGroupedValueWithoutLosingItsSiblings(): void
	{
		[$db, $registry] = $this->fixture();
		$db->sql("UPDATE users SET nickname = 'Ada', settings = '{\"old\":true}' WHERE id=1");
		$session = new Session($db, $registry);
		$users = $registry->getCollection('users');
		$query = $session->query($users);
		$query->select('userId', $query->displayName->as('details.name'), $query->preferences->as('details.json'));
		$user = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$details = $user->details;
		$session->update(['userId' => 1, 'preferences' => ['new.key' => 2]], $users);
		$session->flush();
		self::assertSame($details, $user->details);
		self::assertSame('Ada', $user->details->name);
		self::assertSame(['new.key' => 2], $user->details->json);
		$session->flush();
		self::assertSame(['settings' => '{"new.key":2}'], $db->fetchOne('SELECT settings FROM users'));
	}

	public function testLogicalFieldsRemainDistinctFromRelationsNamedAfterColumns(): void
	{
		[$db, $registry] = $this->fixture();
		$session = new Session($db, $registry);
		$users = $registry->getCollection('users');
		$session->update(['userId' => 1, 'displayName' => 'Ada', 'preferences' => ['theme' => 'dark']], $users);
		$session->update(['displayName' => 'Grace'], $users)->identity(1);

		self::assertTrue($session->flush());
		self::assertSame(['id' => 1, 'nickname' => 'Grace', 'settings' => '{"theme":"dark"}'], $db->fetchOne('SELECT * FROM users WHERE id = 1'));
		self::assertSame('Old', $db->fetchOne('SELECT bio FROM profiles WHERE user_id = 1')['bio']);
	}

	/** @return array{Database, Registry} */
	private function fixture(): array
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, nickname TEXT, settings TEXT)');
		$db->sql('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL UNIQUE, bio TEXT NOT NULL)');
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, text TEXT NOT NULL)');
		$db->sql('CREATE TABLE replies (id INTEGER PRIMARY KEY, note_id INTEGER NOT NULL, text TEXT NOT NULL)');
		$db->sql('INSERT INTO users (id) VALUES (1)');
		$db->sql("INSERT INTO profiles VALUES (1, 1, 'Old')");

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('userId');
		$users->field('userId', 'int')->column('id');
		$users->field('displayName', 'string')->column('nickname')->nullable(true);
		$users->field('preferences', 'json')->column('settings')->nullable(true);
		foreach (['profile', 'id', 'nickname', 'settings'] as $name) {
			$users->hasOne($name, 'profiles')->innerKey('userId')->outerKey('user');
		}
		$users->hasMany('notes', 'notes')->innerKey('userId')->outerKey('user');
		$profiles = $definitions->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int')->autoIncrement(true);
		$profiles->field('user', 'int')->column('user_id');
		$profiles->field('bio', 'string');
		$profiles->unique('user');
		$notes = $definitions->collection('notes')->primaryKey('id');
		$notes->field('id', 'int')->autoIncrement(true);
		$notes->field('user', 'int')->column('user_id');
		$notes->field('text', 'string');

		$notes->hasMany('replies', 'replies')->innerKey('id')->outerKey('note');
		$replies = $definitions->collection('replies')->primaryKey('id');
		$replies->field('id', 'int')->autoIncrement(true);
		$replies->field('note', 'int')->column('note_id');
		$replies->field('text', 'string');

		return [$db, $definitions->build()];
	}
}
