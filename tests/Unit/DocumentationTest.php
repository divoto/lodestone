<?php

use Divoto\Lodestone\View\Chat;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

$page = fn (string $name) => file_get_contents(__DIR__."/../../docs/{$name}.md");

it('describes every command and option', function () use ($page) {
    foreach (Arr::where(Artisan::all(), fn ($command, $name) => str_starts_with($name, 'vector:')) as $name => $command) {
        $section = Str::before(Str::after($page('commands'), "## {$name}"), "\n## ");
        expect($page('commands'))->toContain("## {$name}");

        foreach ($command->getDefinition()->getOptions() as $option) {
            if (str_starts_with($command::class, 'Divoto\\') && ! in_array($option->getName(), array_keys(Artisan::all()['list']->getApplication()->getDefinition()->getOptions()), true)) {
                expect($section)->toContain("`--{$option->getName()}");
            }
        }
    }
});

it('describes every setting', function () use ($page) {
    $settings = require __DIR__.'/../../config/lodestone.php';
    $nested = ['defaults', 'embedder', 'quantize', 'chat'];
    $names = [...array_diff(array_keys($settings), $nested), ...array_merge(...array_map(fn (string $group) => array_map(fn (string $name) => "{$group}.{$name}", array_keys($settings[$group])), $nested))];

    foreach ($names as $name) {
        expect($page('configuration'))->toContain("| `{$name}` |");
    }
});

it('describes everything about the chat', function () use ($page) {
    foreach ((new ReflectionMethod(Chat::class, '__construct'))->getParameters() as $option) {
        $option->getName() === 'search' ?: expect($page('chat'))->toContain("| `{$option->getName()}` |");
    }

    preg_match_all('/var\((--lodestone-chat-[a-z-]+)/', file_get_contents(__DIR__.'/../../resources/dist/chat.css'), $variables);
    foreach (array_unique($variables[1]) as $variable) {
        expect($page('chat'))->toContain("| `{$variable}` |");
    }
});

it('mentions every source, chunker, embedder and event', function () use ($page) {
    foreach (['Sources', 'Chunkers', 'Embedders', 'Events'] as $folder) {
        foreach (glob(__DIR__."/../../src/Ingest/{$folder}/*.php") as $file) {
            in_array($name = basename($file, '.php'), ['RowSource', 'OpensFiles'], true) ?: expect($page('indexes'))->toContain($name);
        }
    }
});

it('has no broken links', function () {
    foreach ([...glob(__DIR__.'/../../docs/*.md'), __DIR__.'/../../README.md'] as $file) {
        preg_match_all('/\]\((?!https?:)([^)#]*)(?:#([^)]*))?\)/', $text = file_get_contents($file), $links, PREG_SET_ORDER);

        foreach ($links as $link) {
            $target = $link[1] === '' ? $file : dirname($file).'/'.$link[1];
            expect(is_file($target))->toBeTrue("{$link[0]} in ".basename($file));

            if (isset($link[2])) {
                preg_match_all('/^#+ (.+)$/m', file_get_contents($target), $headings);
                expect(array_map(fn (string $heading) => preg_replace(['/[^\w\- ]/u', '/ /'], ['', '-'], strtolower($heading)), $headings[1]))->toContain($link[2]);
            }
        }
    }
});
