<?php

declare(strict_types=1);

use GlobalNewsScraper\Source;

// The source catalog is far too long for llm.txt and gets its own generated file.
return [
    'catalogs' => [
        'sources' => ['enum' => Source::class, 'file' => 'llm-sources.txt'],
    ],
];
