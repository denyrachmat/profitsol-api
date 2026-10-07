<?php

namespace App\Database\Eloquent\Relations;

use Awobaz\Compoships\Database\Eloquent\Relations\HasOne as ComposhipsHasOne;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ChunkedComposhipsHasOne extends ComposhipsHasOne
{
    protected array $eagerModels = [];

    protected int $chunkSize;

    public function __construct(
        Builder $query,
        Model $parent,
        $foreignKey = null,
        $localKey = null,
        int $chunkSize = 900
    ) {
        parent::__construct($query, $parent, $foreignKey, $localKey);

        // 2 bound parameters per tuple, keep well under SQL Server's 2100 limit
        $this->chunkSize = $chunkSize;
    }

    public function addEagerConstraints(array $models)
    {
        // Only composite-key eager loads need chunking; single-key unchanged
        if (!is_array($this->localKey)) {
            parent::addEagerConstraints($models);
            return;
        }

        $this->eagerModels = $models;
    }

    public function getEager()
    {
        if (!is_array($this->localKey)) {
            return parent::getEager();
        }

        $modelKeys = $this->getKeys($this->eagerModels, $this->localKey);

        if ($modelKeys === []) {
            $this->eagerKeysWereEmpty = true;
            return parent::getEager();
        }

        $results = $this->related->newCollection();

        foreach (array_chunk($modelKeys, $this->chunkSize) as $chunk) {
            $query = clone $this->query;
            $query->whereIn($this->foreignKey, $chunk);

            foreach ($query->get() as $related) {
                $results->push($related);
            }
        }

        return $results;
    }
}
