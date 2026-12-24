<?php

declare(strict_types=1);

/*
 * Child process of MoviePersistConcurrencyTest: persists movies that all credit the same performers.
 *   php tests/Integration/Support/persist-shared-cast.php <worker number> <movies>
 * Even workers list the cast forwards and odd workers backwards.
 */

use App\Data\Crawl\MovieDraft;
use App\Data\Crawl\PerformerDraft;
use App\Services\Persist\MoviePersister;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../../vendor/autoload.php';
(require __DIR__ . '/../../../bootstrap/app.php')->make(Kernel::class)->bootstrap();

[, $worker, $movies] = $argv;
$cast = array_map(
    static fn(int $n): PerformerDraft => new PerformerDraft(sourceSlug: 'shared', externalId: "actress-{$n}", nameKanji: '葵さくら', birthDate: sprintf('19%02d-01-01', 70 + $n)),
    range(1, 8),
);
if ((int) $worker % 2 === 1) {
    $cast = array_reverse($cast);
}

for ($movie = 1; $movie <= (int) $movies; $movie++) {
    app(MoviePersister::class)->persist(new MovieDraft(
        sourceSlug: 'shared',
        sourceUrl: "https://shared.test/{$worker}/{$movie}",
        code: sprintf('WRK%d-%03d', $worker, $movie),
        titleJp: "Movie {$movie}",
        performers: $cast,
    ));
}

echo 'done';
