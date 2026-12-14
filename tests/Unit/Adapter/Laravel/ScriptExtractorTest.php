<?php

declare(strict_types=1);

namespace QaImpact\Tests\Unit\Adapter\Laravel;

use PHPUnit\Framework\TestCase;
use QaImpact\Adapter\Laravel\Extractor\ScriptExtractor;
use QaImpact\Adapter\Laravel\LaravelFacts;
use QaImpact\Index\Extraction\ConfigFact;

final class ScriptExtractorTest extends TestCase
{
    public function testReadsFrontEndFilesUnderResources(): void
    {
        $extractor = new ScriptExtractor();

        foreach (['resources/js/app.js', 'resources/js/Pages/Show.vue', 'resources/ts/Page.tsx', 'resources/css/app.css', 'resources/sass/_vars.scss'] as $path) {
            self::assertTrue($extractor->supports($path), $path);
        }
        foreach (['public/build/app.js', 'vite.config.js', 'resources/views/home.blade.php', 'resources/js/data.json'] as $path) {
            self::assertFalse($extractor->supports($path), $path);
        }
    }

    public function testReadsImportsExportsAndRequires(): void
    {
        $facts = self::extract(<<<'JS'
            import './bootstrap';
            import Layout from '@/Layouts/App.vue';
            import { ref, computed } from "vue";
            import type { User } from '../types';
            import * as utils from './utils?raw';
            export { default as Button } from './Button.vue';
            export * from './icons';
            const Modal = () => import('./Modal.vue');
            const legacy = require('./legacy');
            // import Old from './Old.vue';
            /* import Older from './Older.vue'; */
            const pages = import.meta.glob('./Pages/**/*.vue');
            const page = import(`./Pages/${name}.vue`);
            const text = 'import x from "./not-code"'.length;
            JS);

        self::assertSame([
            ['import', './bootstrap', 1],
            ['import', '@/Layouts/App.vue', 2],
            ['import', 'vue', 3],
            ['import', '../types', 4],
            ['import', './utils?raw', 5],
            ['export', './Button.vue', 6],
            ['export', './icons', 7],
            ['import()', './Modal.vue', 8],
            ['require()', './legacy', 9],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value, $f->line], $facts), 'comments, globs, template literals and text in strings are skipped');
    }

    public function testReadsStyleImportsAndVueStyleBlocks(): void
    {
        $facts = self::extract(<<<'VUE'
            <template><div /></template>
            <!-- import Hidden from './Hidden.vue' -->
            <style>
            @import 'tailwindcss';
            @import url("./table.css");
            @use 'variables' as *;
            </style>
            VUE);

        self::assertSame([
            ['@import', 'tailwindcss'],
            ['@import', './table.css'],
            ['@import', 'variables'],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value], $facts));
    }

    public function testReadsTheRoutesAPageSendsRequestsTo(): void
    {
        $facts = array_values(array_filter(self::extract(<<<'VUE'
            <script>
            export default {
                methods: {
                    store() { this.form.post(this.route('users.store').url()) },
                    update() { this.form.post(this.route('users.update', this.user.id).url(), { onSuccess: () => {} }) },
                    destroy() { this.$inertia.delete(this.route('users.destroy', this.user.id)) },
                    restore() { router.put(route("users.restore", id)) },
                    upload() { axios.patch('/api/avatar?size=2', data) },
                    search() { router.get(route('users')) },
                    computed() { form.post(url) },
                    later() { form.post(`/users/${id}`) },
                },
            }
            // form.post(route('commented.out'))
            </script>
            <template>
                <Link method="post" :href="route('logout')" as="button">Log out</Link>
                <inertia-link :href="route('users.edit', user.id)">Edit</inertia-link>
            </template>
            VUE), static fn(ConfigFact $f): bool => LaravelFacts::REQUEST === $f->type));

        self::assertSame([
            ['post', 'users.store', [], 4],
            ['post', 'users.update', [], 5],
            ['delete', 'users.destroy', [], 6],
            ['put', 'users.restore', [], 7],
            ['patch', '/api/avatar', ['url' => true], 8],
            ['post', 'logout', [], 17],
        ], array_map(static fn(ConfigFact $f): array => [$f->name, $f->value, $f->data, $f->line], $facts), 'GET requests, links, computed names and URLs, and comments are left out');
    }

    /**
     * @return list<ConfigFact>
     */
    private static function extract(string $code): array
    {
        return (new ScriptExtractor())->extract($code, 'c0ffee', 'resources/js/Pages/Show.vue')->config;
    }
}
