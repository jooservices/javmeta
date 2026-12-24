<?php

declare(strict_types=1);

/*
 * Where a source itself states how many items its whole catalogue has. crawler:measure-catalog-sizes reads that one page.
 *
 * Only a number the site states for its complete movie listing belongs here. A source without an entry has an unknown size:
 * a last page number, a "new releases" window, a count of performers or a figure from another website is not its total.
 *
 * url    the page to read; the first movie listing URL of the source when absent
 * json   the top-level key of a JSON answer that holds the number
 * text   a pattern on the visible text of the page; group 1 is the number
 * header the response header that holds the number
 */
return [
    'sources' => [
        '10musume' => ['json' => 'TotalRows'],
        'avwiki' => ['header' => 'X-WP-Total'],
        'caribbeancompr' => ['text' => '/All Movies \(([\d,]+) movies\)/u'],
        'deeps' => ['text' => '/作品一覧 全 ?([\d,]+) ?タイトル/u'],
        'digitalark' => ['text' => '/全 ?([\d,]+) ?件中/u'],
        'gravidia' => ['text' => '/([\d,]+) ?件中 ?[\d,]+~/u'],
        'hiyoko' => ['text' => '/全 ?([\d,]+) ?件/u'],
        'jable' => ['text' => '/Last Release ([\d,]+) videos/u'],
        'muramura' => ['json' => 'TotalRows'],
        'naturalhigh' => ['text' => '/作品一覧 ([\d,]+) ?作品/u'],
        // The listing page is an empty shell; its script reads this file.
        'onepondo' => ['url' => 'https://en.1pondo.tv/dyn/phpauto/movie_lists/list_newest_0.json', 'json' => 'TotalRows'],
        'pacopacomama' => ['json' => 'TotalRows'],
        'tokyohot' => ['text' => '/([\d,]+) items found/u'],
        'yuira' => ['text' => '/([\d,]+) ?件 ?並び替え/u'],
    ],
];
