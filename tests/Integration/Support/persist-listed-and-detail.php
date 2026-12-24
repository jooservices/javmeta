<?php

declare(strict_types=1);

/*
 * Child process of ListedMovieConcurrencyTest: stores the same movies as the other processes, as a listing or a detail job does.
 *   php tests/Integration/Support/persist-listed-and-detail.php <listing|detail> <movies> <start time>
 * Every pair of movies introduces two performers nobody has stored yet, and both processes meet at each movie.
 */

use App\Data\Crawl\MovieDraft;
use App\Data\Crawl\PerformerDraft;
use App\Services\Persist\MoviePersister;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../../vendor/autoload.php';
(require __DIR__ . '/../../../bootstrap/app.php')->make(Kernel::class)->bootstrap();

[, $role, $movies, $start] = $argv;
$isDetail = $role === 'detail';
$persister = app(MoviePersister::class);

for ($movie = 1; $movie <= (int) $movies; $movie++) {
    // The detail job walks each pair in the other order, so both processes also store different movies with the same new cast.
    $number = $isDetail ? $movie + ($movie % 2 === 1 ? 1 : -1) : $movie;
    $pair = intdiv($number - 1, 2);
    $draft = new MovieDraft(
        sourceSlug: 'shared',
        sourceUrl: "https://shared.test/{$number}",
        code: sprintf('LST-%03d', $number),
        titleJp: "Movie {$number}",
        maker: 'Maker',
        genres: ['Genre'],
        performers: array_map(
            static fn(int $n): PerformerDraft => new PerformerDraft(sourceSlug: 'shared', externalId: "new-{$pair}-{$n}", nameKanji: "新人{$pair}の{$n}"),
            [1, 2],
        ),
        coverUrl: $isDetail ? "https://shared.test/{$number}.jpg" : null,
    );
    $wait = (float) $start + intdiv($movie - 1, 2) * 0.25 - microtime(true);
    if ($movie % 2 === 1 && $wait > 0) {
        usleep((int) ($wait * 1_000_000));
    }
    $isDetail ? $persister->persist($draft) : $persister->persistCard($draft);
}

echo 'done';
