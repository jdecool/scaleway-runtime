<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime;

/**
 * The human-readable summary of the Function Runtime Catalogue, published as the index of its GitHub Pages next to the
 * JSON: one row per extension, one column per Function Runtime.
 */
final readonly class FunctionRuntimeCataloguePage
{
    private const string REPOSITORY = 'https://github.com/jdecool/scaleway-runtime';

    public function __construct(
        private FunctionRuntimeCatalogue $catalogue,
    ) {
    }

    public function render(): string
    {
        $functionRuntimes = $this->catalogue->functionRuntimes;
        $extensions = array_keys(array_merge(...array_column($functionRuntimes, 'extensions')));
        sort($extensions);

        $headers = '';
        foreach ($functionRuntimes as $name => $functionRuntime) {
            $headers .= \sprintf(
                '<th scope="col">%s<span class="meta">PHP %s</span><span class="meta">measured <time datetime="%s">%s</time></span></th>',
                self::escape($name),
                self::escape($functionRuntime['php']),
                self::escape($functionRuntime['measuredAt']),
                self::escape(substr($functionRuntime['measuredAt'], 0, 10)),
            );
        }

        $rows = '';
        foreach ($extensions as $extension) {
            $cells = '';
            $partial = false;
            foreach ($functionRuntimes as $functionRuntime) {
                $version = $functionRuntime['extensions'][$extension] ?? null;
                $partial = $partial || null === $version;
                $cells .= null === $version
                    ? '<td class="absent"><span aria-hidden="true">-</span><span class="visually-hidden">absent</span></td>'
                    : '<td>'.self::escape($version).'</td>';
            }
            // Only absence marks a row: built-in extensions follow the PHP version, so differing versions are the norm.
            $rows .= \sprintf("<tr%s><th scope=\"row\">%s</th>%s</tr>\n", $partial ? ' class="partial"' : '', self::escape($extension), $cells);
        }

        // Fixed column widths keep the columns still while filtering; past the viewport, the table scrolls, within a positioned
        // box so that its visually hidden labels cannot widen the page.
        $minWidth = 11 * (1 + \count($functionRuntimes));
        $json = self::escape(basename(FunctionRuntimeCatalogue::URL));
        $repository = self::escape(self::REPOSITORY);

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Function Runtime Catalogue - Scaleway Runtime</title>
            <style>
            :root { color-scheme: light dark; --fg: #1c2024; --muted: #5b636b; --bg: #fff; --line: #e3e6e9; --head: #f5f6f7; --mark: #fdf3e1; --accent: #4f2fb3; }
            @media (prefers-color-scheme: dark) { :root { --fg: #e8eaed; --muted: #a3aab2; --bg: #15171a; --line: #2c3036; --head: #1d2024; --mark: #3a2e17; --accent: #b6a3ff; } }
            * { box-sizing: border-box; }
            [hidden] { display: none !important; }
            body { margin: 0; background: var(--bg); color: var(--fg); font: 16px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
            main { max-width: 60rem; margin: 0 auto; padding: 3rem 1.25rem 4rem; }
            h1 { margin: 0 0 .75rem; font-size: 1.75rem; line-height: 1.2; letter-spacing: -.01em; }
            p { margin: 0 0 .75rem; max-width: 42rem; }
            a { color: var(--accent); }
            code, pre { font: .9em ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; background: var(--head); border: 1px solid var(--line); border-radius: 4px; padding: .1em .35em; }
            pre { width: fit-content; max-width: 100%; margin: 0 0 .75rem; padding: .5rem .75rem; overflow-x: auto; }
            pre code { font: inherit; background: none; border: 0; padding: 0; }
            .links { display: flex; flex-wrap: wrap; gap: .5rem 1.5rem; margin: 1.25rem 0 2rem; padding: 0; list-style: none; }
            .tools { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem; margin-bottom: .75rem; }
            .tools label { display: flex; align-items: center; gap: .5rem; font-weight: 600; white-space: nowrap; flex: 0 1 22rem; }
            .tools input { font: inherit; font-weight: 400; min-width: 0; flex: 1; padding: .35rem .6rem; color: inherit; background: var(--bg); border: 1px solid var(--muted); border-radius: 6px; }
            .tools input:focus { outline: 2px solid var(--accent); outline-offset: 1px; }
            .legend { margin: 0; color: var(--muted); font-size: .875rem; }
            .swatch { display: inline-block; width: .8rem; height: .8rem; margin-right: .35rem; vertical-align: -.1rem; background: var(--mark); border: 1px solid var(--line); border-radius: 2px; }
            .scroll { position: relative; overflow-x: auto; border: 1px solid var(--line); border-radius: 8px; }
            table { width: 100%; table-layout: fixed; border-collapse: collapse; font-variant-numeric: tabular-nums; }
            th, td { padding: .45rem .9rem; text-align: left; white-space: nowrap; border-bottom: 1px solid var(--line); }
            thead th { vertical-align: bottom; background: var(--head); font-size: .95rem; }
            tbody th { font: 500 .9rem ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
            tbody tr:last-child > * { border-bottom: 0; }
            tbody tr:hover { background: var(--head); }
            tr.partial, tr.partial:hover { background: var(--mark); }
            .meta { display: block; color: var(--muted); font-size: .8rem; font-weight: 400; }
            .absent { color: var(--muted); }
            #matches { margin-top: .75rem; }
            .visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
            </style>
            </head>
            <body>
            <main>
            <h1>Function Runtime Catalogue</h1>
            <p>The PHP version and extensions measured on each Scaleway Function Runtime, named and versioned as Composer sees them, which <code>scaleway-doctor</code> checks an application's Platform Requirements against.</p>
            <p>Download the latest measurement into your application with:</p>
            <pre><code>vendor/bin/scaleway-doctor --update-catalogue</code></pre>
            <ul class="links">
            <li><a href="{$json}">Raw JSON ({$json})</a></li>
            <li><a href="{$repository}">jdecool/scaleway-runtime on GitHub</a></li>
            </ul>
            <div class="tools">
            <label hidden>Filter extensions <input type="search" id="filter" autocomplete="off" spellcheck="false"></label>
            <p class="legend"><span class="swatch"></span>Highlighted extensions are absent from at least one Function Runtime.</p>
            </div>
            <div class="scroll">
            <table style="min-width: {$minWidth}rem">
            <caption class="visually-hidden">Extension versions by Function Runtime</caption>
            <thead><tr><th scope="col">Extension</th>{$headers}</tr></thead>
            <tbody>
            {$rows}</tbody>
            </table>
            </div>
            <p class="legend" id="matches" role="status"></p>
            </main>
            <script>
            const filter = document.getElementById('filter');
            const rows = document.querySelectorAll('tbody tr');
            const matches = document.getElementById('matches');
            filter.parentElement.hidden = false;
            filter.addEventListener('input', () => {
              const text = filter.value.trim().toLowerCase();
              let shown = 0;
              for (const row of rows) {
                row.hidden = !row.firstElementChild.textContent.includes(text);
                shown += row.hidden ? 0 : 1;
              }
              matches.textContent = shown ? '' : 'No extension matches.';
            });
            </script>
            </body>
            </html>

            HTML;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
    }
}
