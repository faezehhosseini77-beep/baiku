<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\File;

/**
 * A throwaway storefront build for tests: one tiny HTML file per whitelisted page, in a
 * temp folder, so tests never depend on `npm run build:site` (CI does not build the site).
 */
trait UsesSiteFixture
{
    protected string $siteDir;

    protected function useSiteFixture(): void
    {
        // Nested in a folder of its own, so "../" from the build folder stays inside it too.
        $root = sys_get_temp_dir().'/baiku-site-'.bin2hex(random_bytes(4));
        $this->siteDir = $root.'/public/site';
        File::ensureDirectoryExists($this->siteDir.'/assets');

        foreach (array_unique(config('site.pages')) as $file) {
            File::put($this->siteDir.'/'.$file, $this->fixtureHtml($file));
        }
        File::put($this->siteDir.'/assets/main-fixture.js', "// fixture\n");

        config(['site.path' => $this->siteDir]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($root));
    }

    protected function fixtureHtml(string $file): string
    {
        return "<!doctype html><html lang=\"fa\" dir=\"rtl\"><title>FIXTURE {$file}</title>"
            ."<script type=\"module\" src=\"/site/assets/main-fixture.js\"></script></html>\n";
    }
}
