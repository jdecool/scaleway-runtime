<?php

declare(strict_types=1);

namespace JDecool\ScalewayRuntime;

/**
 * The project page, published as the index of the GitHub Pages next to the Function Runtime Catalogue JSON: what the
 * project is, how to install it, then the catalogue's human-readable summary, one row per extension and one column per
 * Function Runtime.
 */
final readonly class ProjectPage
{
    private const string REPOSITORY = 'https://github.com/jdecool/scaleway-runtime';
    private const string TITLE = 'Scaleway Runtime - Symfony Runtime for Scaleway Serverless Functions';
    private const string HANDLER = __DIR__.'/../resources/handler.php';
    private const string DESCRIPTION = 'A Symfony Runtime that runs unchanged Symfony and PHP applications on Scaleway Serverless Functions, with the tools to check, package, deploy and emulate them locally.';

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
        $minWidth = 12 * (1 + \count($functionRuntimes));
        $json = self::escape(basename(FunctionRuntimeCatalogue::URL));
        $repository = self::escape(self::REPOSITORY);
        $title = self::escape(self::TITLE);
        $description = self::escape(self::DESCRIPTION);
        // The very stub scaleway-init writes, so that the page cannot drift from it.
        $handler = self::escape(rtrim((string) file_get_contents(self::HANDLER)));
        // The JSON's URL is a public contract, so the page is served from its directory.
        $url = self::escape(\dirname(FunctionRuntimeCatalogue::URL).'/');

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>{$title}</title>
            <meta name="description" content="{$description}">
            <link rel="canonical" href="{$url}">
            <meta property="og:type" content="website">
            <meta property="og:site_name" content="Scaleway Runtime">
            <meta property="og:title" content="{$title}">
            <meta property="og:description" content="{$description}">
            <meta property="og:url" content="{$url}">
            <meta name="twitter:card" content="summary">
            <style>
            :root { color-scheme: light dark; --fg: #1f2328; --muted: #59636e; --bg: #fff; --surface: #f6f8fa; --line: #d1d9e0; --accent: #0969da; --action: #0969da; --action-hover: #0757b8; --mark: #fff8c5; --mark-line: #e9d27a; --select: #b6e3ff; }
            @media (prefers-color-scheme: dark) { :root { --fg: #f0f6fc; --muted: #9198a1; --bg: #0d1117; --surface: #151b23; --line: #3d444d; --accent: #4493f8; --action: #1f6feb; --action-hover: #1158c7; --mark: #2e2a1a; --mark-line: #5c4d1c; --select: #1f4b7a; } }
            * { box-sizing: border-box; }
            [hidden] { display: none !important; }
            html { scroll-padding-top: 80px; scrollbar-color: var(--line) var(--bg); }
            body { margin: 0; background: var(--bg); color: var(--fg); font: 16px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", "Noto Sans", Helvetica, Arial, sans-serif; }
            ::selection { background: var(--select); }
            a { color: var(--accent); text-underline-offset: .2em; }
            a:hover { text-decoration-thickness: 2px; }
            :focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; border-radius: 4px; }
            .container { max-width: 1088px; margin: 0 auto; padding: 0 24px; }
            .site { position: sticky; top: 0; z-index: 1; background: var(--bg); border-bottom: 1px solid var(--line); }
            .site .container { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 4px 24px; min-height: 64px; }
            .brand { color: var(--fg); font-weight: 600; text-decoration: none; }
            .site nav ul { display: flex; flex-wrap: wrap; gap: 4px 24px; margin: 0; padding: 0; list-style: none; font-size: 14px; }
            .site nav a { color: var(--muted); text-decoration: none; }
            .site nav a:hover { color: var(--fg); }
            h1 { margin: 0 0 12px; font-size: 48px; font-weight: 600; line-height: 1.15; letter-spacing: -.02em; }
            h2 { margin: 0 0 12px; font-size: 24px; font-weight: 600; line-height: 1.25; }
            p { margin: 0 0 16px; max-width: 70ch; }
            .hero { padding: 80px 0 64px; }
            .lead { margin-bottom: 32px; color: var(--muted); font-size: 20px; line-height: 1.4; max-width: 46ch; }
            section { padding: 48px 0; border-top: 1px solid var(--line); }
            code, pre { font: 14px/1.5 ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace; }
            :not(pre) > code { padding: 2px 6px; background: var(--surface); border-radius: 6px; font-size: 85%; white-space: nowrap; }
            pre { margin: 0 0 24px; padding: 16px; overflow-x: auto; background: var(--surface); border: 1px solid var(--line); border-radius: 6px; }
            .hero .command { width: fit-content; max-width: 100%; }
            .command { display: flex; align-items: flex-start; margin-bottom: 24px; background: var(--surface); border: 1px solid var(--line); border-radius: 6px; }
            .command pre { flex: 1; min-width: 0; margin: 0; border: 0; }
            .copy { flex: none; margin: 8px 8px 8px 0; display: grid; place-items: center; width: 32px; height: 32px; padding: 0; color: var(--muted); background: var(--surface); border: 1px solid var(--line); border-radius: 6px; cursor: pointer; transition: color .12s ease-out, border-color .12s ease-out; }
            .copy:hover { color: var(--fg); border-color: var(--muted); }
            .copy svg { width: 16px; height: 16px; fill: currentColor; }
            .actions { display: flex; flex-wrap: wrap; gap: 12px; margin: 0; padding: 0; list-style: none; }
            .button { display: inline-block; padding: 8px 16px; border: 1px solid var(--line); border-radius: 6px; background: var(--surface); color: var(--fg); font-size: 14px; font-weight: 600; line-height: 20px; text-decoration: none; transition: background-color .12s ease-out, border-color .12s ease-out; }
            .button:hover { border-color: var(--muted); }
            .button.primary { background: var(--action); border-color: var(--action); color: #fff; }
            .button.primary:hover { background: var(--action-hover); border-color: var(--action-hover); }
            figure { width: fit-content; max-width: 100%; margin: 24px 0 0; }
            figure pre { margin: 0; }
            .file { display: block; margin-bottom: 8px; color: var(--muted); font-size: 14px; }
            .tools { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px 24px; margin-bottom: 16px; }
            .tools label { display: flex; align-items: center; gap: 12px; flex: 0 1 360px; font-size: 14px; font-weight: 600; white-space: nowrap; }
            .tools input { flex: 1; min-width: 0; padding: 4px 12px; font: inherit; font-weight: 400; line-height: 22px; color: inherit; background: var(--bg); border: 1px solid var(--line); border-radius: 6px; }
            .tools input:focus { border-color: var(--accent); outline: 1px solid var(--accent); outline-offset: 0; }
            .legend { margin: 0; color: var(--muted); font-size: 14px; }
            .swatch { display: inline-block; width: 12px; height: 12px; margin-right: 8px; vertical-align: -1px; background: var(--mark); border: 1px solid var(--mark-line); border-radius: 2px; }
            .scroll { position: relative; overflow-x: auto; border: 1px solid var(--line); border-radius: 6px; }
            table { width: 100%; table-layout: fixed; border-collapse: collapse; font-size: 14px; font-variant-numeric: tabular-nums; }
            th, td { padding: 8px 16px; text-align: left; white-space: nowrap; border-bottom: 1px solid var(--line); }
            td { font-family: ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace; font-size: 13px; }
            thead th { vertical-align: bottom; background: var(--surface); font-weight: 600; }
            tbody th { font: 400 13px ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace; }
            tbody tr:last-child > * { border-bottom: 0; }
            tbody tr:hover { background: var(--surface); }
            tr.partial, tr.partial:hover { background: var(--mark); }
            .meta { display: block; color: var(--muted); font-size: 12px; font-weight: 400; }
            .absent { color: var(--muted); }
            #matches:not(:empty) { margin-top: 16px; }
            .site-footer { padding: 24px 0 48px; border-top: 1px solid var(--line); color: var(--muted); font-size: 14px; }
            .site-footer p { margin: 0; max-width: none; }
            .visually-hidden { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
            @media (max-width: 720px) {
              html { scroll-padding-top: 16px; }
              .site { position: static; }
              .site nav ul { gap: 4px 16px; }
              table { table-layout: auto; min-width: 0 !important; }
              th, td { padding: 8px; }
              thead th { white-space: normal; }
              thead time { white-space: nowrap; }
              .hero { padding: 48px 0 40px; }
              h1 { font-size: 36px; }
              .lead { font-size: 18px; }
              .site .container { padding-block: 12px; }
            }
            </style>
            </head>
            <body>
            <header class="site">
            <div class="container">
            <a class="brand" href="#top">Scaleway Runtime</a>
            <nav aria-label="Project"><ul>
            <li><a href="{$repository}/blob/main/docs/README.md">Documentation</a></li>
            <li><a href="{$repository}/tree/main/example">Example</a></li>
            <li><a href="#function-runtime-catalogue">Catalogue</a></li>
            <li><a href="https://packagist.org/packages/jdecool/scaleway-runtime">Packagist</a></li>
            <li><a href="{$repository}">GitHub</a></li>
            </ul></nav>
            </div>
            </header>
            <main class="container" id="top">
            <div class="hero">
            <h1>Scaleway Runtime</h1>
            <p class="lead">A <a href="https://symfony.com/doc/current/components/runtime.html">Symfony Runtime</a> that runs unchanged Symfony and PHP applications on <a href="https://www.scaleway.com/en/serverless-functions/">Scaleway Serverless Functions</a>.</p>
            <div class="command"><pre><code>composer require jdecool/scaleway-runtime
            vendor/bin/scaleway-init</code></pre></div>
            <ul class="actions">
            <li><a class="button primary" href="{$repository}/blob/main/docs/README.md">Read the documentation</a></li>
            <li><a class="button" href="{$repository}#readme">View on GitHub</a></li>
            </ul>
            </div>
            <section aria-labelledby="how-it-works">
            <h2 id="how-it-works">How it works</h2>
            <p>Scaleway calls a PHP function <code>handle(\$event, \$context)</code> for each Invocation.
            This package provides that function, boots your unchanged Front Controller once per Warm Process, turns each Event into a Symfony <code>Request</code> and each <code>Response</code> back into a Function Response.</p>
            <p>It also ships the tools to check, package and deploy the function, and to emulate it locally, as the <a href="{$repository}/tree/main/example">example application</a> does.</p>
            <figure>
            <figcaption class="file">handler.php, written by <code>scaleway-init</code></figcaption>
            <pre><code>{$handler}</code></pre>
            </figure>
            </section>
            <section aria-labelledby="function-runtime-catalogue">
            <h2 id="function-runtime-catalogue">Function Runtime Catalogue</h2>
            <p>The PHP version and extensions measured on each Scaleway Function Runtime, named and versioned as Composer sees them, which <code>scaleway-doctor</code> checks an application's Platform Requirements against.</p>
            <p>Download the latest measurement into your application with the command below, or read it as <a href="{$json}">raw JSON</a>.</p>
            <div class="command"><pre><code>vendor/bin/scaleway-doctor --update-catalogue</code></pre></div>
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
            </section>
            </main>
            <footer class="site-footer">
            <div class="container"><p><a href="{$repository}">jdecool/scaleway-runtime</a>, MIT licensed. Not an official Scaleway project.</p></div>
            </footer>
            <script>
            const icons = {
              copy: '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M0 6.75C0 5.784.784 5 1.75 5h1.5a.75.75 0 0 1 0 1.5h-1.5a.25.25 0 0 0-.25.25v7.5c0 .138.112.25.25.25h7.5a.25.25 0 0 0 .25-.25v-1.5a.75.75 0 0 1 1.5 0v1.5A1.75 1.75 0 0 1 9.25 16h-7.5A1.75 1.75 0 0 1 0 14.25Z"/><path d="M5 1.75C5 .784 5.784 0 6.75 0h7.5C15.216 0 16 .784 16 1.75v7.5A1.75 1.75 0 0 1 14.25 11h-7.5A1.75 1.75 0 0 1 5 9.25Zm1.75-.25a.25.25 0 0 0-.25.25v7.5c0 .138.112.25.25.25h7.5a.25.25 0 0 0 .25-.25v-7.5a.25.25 0 0 0-.25-.25Z"/></svg>',
              copied: '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M13.78 4.22a.75.75 0 0 1 0 1.06l-7.25 7.25a.75.75 0 0 1-1.06 0L2.22 9.28a.751.751 0 0 1 .018-1.042.751.751 0 0 1 1.042-.018L6 10.94l6.72-6.72a.75.75 0 0 1 1.06 0Z"/></svg>',
            };
            // Added by the script, as copying needs it: without JavaScript, the command stays selectable text.
            for (const command of document.querySelectorAll('.command')) {
              const button = document.createElement('button');
              button.type = 'button';
              button.className = 'copy';
              button.ariaLabel = 'Copy';
              button.innerHTML = icons.copy;
              button.addEventListener('click', async () => {
                await navigator.clipboard.writeText(command.querySelector('code').textContent);
                button.ariaLabel = 'Copied';
                button.innerHTML = icons.copied;
                setTimeout(() => { button.ariaLabel = 'Copy'; button.innerHTML = icons.copy; }, 2000);
              });
              command.append(button);
            }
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
