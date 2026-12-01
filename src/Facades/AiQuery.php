<?php

namespace Scholar\AiQuery\Facades;

use Illuminate\Support\Facades\Facade;
use Scholar\AiQuery\AiQueryResult;
use Scholar\AiQuery\Support\QueryableDefinition;

/**
 * @method static QueryableDefinition register(string $key, string $modelClass)
 * @method static AiQueryResult ask(string $prompt, ?string $instructions = null)
 * @method static ?string prettyNameFor(\Illuminate\Database\Eloquent\Model $model)
 * @method static array<int, array<string, mixed>> formatResults(iterable<int, mixed> $rows, ?string $targetKey = null)
 */
final class AiQuery extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Scholar\AiQuery\AiQueryService::class;
    }
}
