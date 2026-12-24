# Catalogue coverage

How much of each source's catalogue is collected, and how many unique movies that makes (JOOXCR-343).

## The two metrics

| Metric | Definition | Stream |
|---|---|---|
| Unique movies | Movies by canonical code (`movies.code_normalized`): one per movie, whatever the number of sources or variants. | `javmeta_movies_total` |
| Source records | Rows of `movie_sources`: one per movie and source. A movie that five sources have counts five times. | `javmeta_catalog_source_records` |

Never add source records, or the sizes of several sources, and call the sum movies.

## Commands

| Command | Schedule (UTC) | What it does |
|---|---|---|
| `crawler:measure-catalog-sizes [--source=] [--delay=5]` | Sunday 04:45 | Reads one page per source that states its total. Skips disabled sources and sources with an open circuit. |
| `crawler:catalog-coverage --refresh` | daily 05:30 | Counts, samples and stores the result. It reads `movie_sources`, `movies` and `crawl_queue` once each, so do not run it in a loop. |
| `crawler:catalog-coverage` | on demand | Prints the stored result; it counts nothing. |

The result is in the shared cache and in the OpenObserve dashboard *JAVMETA Data growth*, tab *Catalogue coverage*. Clearing the cache
makes the sizes and the rate unknown until the commands ran again.

## Where a size comes from

| Origin | Meaning |
|---|---|
| `site_count` | The site states the number for its complete movie listing. The rule per source is in `config/javmeta_catalog_size.php`; a fixture proves each one. A measurement is kept for 30 days. |
| `unknown` | The source has no rule, its page no longer states one number, or the last measurement is too old. Percent and days are then unknown too. |

Not used as a size: a last page number (minnanoav pages never end, and several adapters report only the highest page link they see), a
"new releases" window (tokuma, gentosha), a count of performers, a ranking, or a figure published by another website.

To add a source: find the page where the site states its total, copy its fixture, add the rule and the case in `SourceCatalogSizeTest`.

## Columns

| Column | Meaning |
|---|---|
| Found | Detail pages of the source in the queue, in every status. |
| Stored | Movies stored from the source. |
| Full data | Stored movies at the top completeness tier (at least 9 of the 11 core fields). The tier belongs to the movie, so another source may have filled it. |
| Complete | Stored divided by size. It can pass 100% when the site removed items, and stay below 100% when two pages of the site are one movie here. |
| Days left | Missing records divided by the records gained per day since the oldest daily count of the last week. Unknown on the first day and while the source gains nothing. |
| Only here, Shared most with | Estimated from a random sample of up to 10,000 movies, one per code. Unknown below 30 sampled movies of the source. |

**Expected unique movies** is an estimate: unique movies now plus, for each source of known size, its missing records times its *only here*
share. Sources of unknown size add nothing, which makes it too low; two unfinished sources that miss the same movie both count it, which
makes it too high. The command prints how many sources have no known size next to it.
