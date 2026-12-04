<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Likes\Events\Liked;
use RoundlyConsulting\Likes\Events\ReactionChanged;
use RoundlyConsulting\Likes\Events\Unliked;
use RoundlyConsulting\Likes\Exceptions\InvalidReactionTypeException;
use RoundlyConsulting\Likes\Facades\Likes;
use RoundlyConsulting\Likes\Http\Resources\LikeResource;
use RoundlyConsulting\Likes\Tests\Models\ActorTestModel;
use RoundlyConsulting\Likes\Tests\Models\PostTestModel;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (likes-for-rust-laravel) copies byte-identical: the likes
 * table's SQLite schema and the wire shapes of a fixed scenario (summaries, the like resource,
 * broadcast payloads and channels, ranking order, error messages). Run with
 * LIKES_WRITE_CONTRACT=1 to rewrite them. Only the default key types on SQLite produce them.
 */

function likesContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('LIKES_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function likesContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

beforeEach(function (): void {
    $defaults = KeyType::fromConfig('likes.key_type') === KeyType::BigInt
        && KeyType::fromConfig('likes.primary_key_type') === KeyType::BigInt;

    if (Schema::getConnection()->getDriverName() !== 'sqlite' || ! $defaults) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['likes'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    likesContract('schema.sqlite.json', likesContractJson($tables));
});

it('matches the wire contract fixture', function (): void {
    // Morph aliases equal to the class basenames: the broadcast `*_type` is the basename in PHP
    // and the morph name in Rust, so this is the one setup where both twins agree byte for byte.
    Relation::morphMap(['ActorTestModel' => ActorTestModel::class, 'PostTestModel' => PostTestModel::class], false);

    config()->set('likes.reactions', ['like', 'love', 'wow']);
    config()->set('likes.weights', ['like' => 1, 'love' => 4]);

    $events = [];
    Event::listen([Liked::class, Unliked::class, ReactionChanged::class], static function (Liked|Unliked|ReactionChanged $event) use (&$events): void {
        $events[] = [
            'event' => $event->broadcastAs(),
            'channel' => $event->broadcastOn()->name,
            'payload' => $event->broadcastWith(),
        ];
    });

    try {
        $ada = ActorTestModel::query()->create();
        $bob = ActorTestModel::query()->create();
        $cyd = ActorTestModel::query()->create();
        $first = PostTestModel::query()->create();
        $second = PostTestModel::query()->create();
        $third = PostTestModel::query()->create();

        $ada->like($first);
        $bob->like($first, 'love');
        $ada->react($first, 'wow');
        $bob->unlike($first, 'love');
        $cyd->like($first);
        $ada->like($second, 'love');

        $invalid = null;

        try {
            Likes::actor($ada)->as('angry')->like($first);
        } catch (InvalidReactionTypeException $exception) {
            $invalid = $exception->getMessage();
        }

        likesContract('wire.json', likesContractJson([
            'summary' => $first->reactionSummary($ada)->toArray(),
            'guest_summary' => $third->reactionSummary()->toArray(),
            'like_resource' => $first->toLikeArray($ada),
            'guest_like_resource' => (new LikeResource($third))->toArray(request()),
            'counts' => [
                'first' => $first->likesCount(),
                'first_wow' => $first->likesCount('wow'),
                'second' => $second->likesCount(),
            ],
            'like_score_order' => PostTestModel::query()->orderByLikeScore()->orderBy('id')->pluck('id')->all(),
            'trending_order' => PostTestModel::query()->orderByTrending()->orderBy('id')->pluck('id')->all(),
            'events' => $events,
            'errors' => [
                'invalid_reaction_type' => $invalid,
            ],
        ]));
    } finally {
        Relation::morphMap([], false);
    }
});
