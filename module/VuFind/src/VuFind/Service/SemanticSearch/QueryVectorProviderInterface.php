<?php

namespace VuFind\Service\SemanticSearch;

interface QueryVectorProviderInterface
{
    public function embed(string $text): ?array;
}
