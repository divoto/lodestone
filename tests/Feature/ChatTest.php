<?php

use Divoto\Lodestone\Casts\AsVector;
use Divoto\Lodestone\Chat\ChatResult;
use Divoto\Lodestone\Chat\ChatSearch;
use Divoto\Lodestone\Chat\Markdown;
use Divoto\Lodestone\Index\VectorIndex;
use Divoto\Lodestone\Ingest\Contracts\Embedder;
use Divoto\Lodestone\Ingest\Contracts\Sink;
use Divoto\Lodestone\Ingest\Contracts\Source;
use Divoto\Lodestone\Ingest\Embedders\CallbackEmbedder;
use Divoto\Lodestone\Ingest\Record;
use Divoto\Lodestone\Ingest\Sinks\EloquentModel;
use Divoto\Lodestone\Ingest\Sources\CallbackSource;
use Divoto\Lodestone\LodestoneServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

/** Two directions: money and time. */
class ShopIndex extends VectorIndex
{
    /** @var array<string, array{string, array<string, mixed>}> */
    public static array $pages = [];

    public function source(): Source
    {
        return CallbackSource::make(function () {
            foreach (self::$pages as $key => [$text, $metadata]) {
                yield new Record($key, $text, $metadata);
            }
        });
    }

    public function embedder(): Embedder
    {
        return CallbackEmbedder::make(static fn (array $texts) => array_map(static fn (string $text) => [
            preg_match_all('/money|refund|pay/i', $text) + 0.1, preg_match_all('/hour|open|time/i', $text) + 0.1,
        ], $texts), 'shop', 2);
    }
}

class EnglishIndex extends ShopIndex
{
    public function narrow(Builder $query): void
    {
        $query->where('metadata->lang', 'en');
    }

    public function chatResult(object $row): ChatResult
    {
        return new ChatResult("Page {$row->source_key}", $row->content, 'javascript:alert(1)');
    }

    public function embedQuestion(string $question): array
    {
        return parent::embedQuestion($question === 'cash?' ? 'refund' : $question);
    }
}

class Notice extends Model
{
    use SoftDeletes;

    protected $connection = 'vectors';

    public $timestamps = false;

    protected $casts = ['embedding' => AsVector::class, 'metadata' => 'array'];
}

class NoticeIndex extends ShopIndex
{
    public string $table = 'notices';

    public function sink(): Sink
    {
        return EloquentModel::make(Notice::class);
    }

    public function createTable(SchemaBuilder $schema): void
    {
        $schema->create('notices', function (Blueprint $table) {
            $table->id();
            $table->string('source_key')->unique();
            $table->text('content');
            $table->json('metadata')->nullable();
            $table->string('content_hash', 64);
            $table->vector('embedding', 2);
            $table->softDeletes();
        });
    }
}

function useChat(array $chat = [], array $indexes = ['shop' => ShopIndex::class]): void
{
    config([
        'cache.default' => 'array',
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'lodestone.indexes' => $indexes,
        'lodestone.chat' => ['indexes' => array_keys($indexes), ...$chat],
    ]);
    // Again, now that the chat is switched on.
    (new LodestoneServiceProvider(app()))->register();
    (new LodestoneServiceProvider(app()))->boot();
    Route::getRoutes()->refreshNameLookups();
}

function buildChat(array $pages, string $index = 'shop'): void
{
    needsExtension();
    ShopIndex::$pages = $pages;
    test()->folder = sys_get_temp_dir().'/lodestone-chat-'.uniqid('', true);
    File::ensureDirectoryExists(test()->folder);
    config([
        'lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'),
        'database.connections.vectors' => ['driver' => 'sqlite', 'database' => test()->folder.'/vectors.sqlite', 'prefix' => ''],
    ]);
    DB::purge('vectors');
    test()->artisan("vector:build {$index} --swap")->assertSuccessful();
}

afterEach(function () {
    if (isset($this->folder)) {
        DB::purge('vectors');
        File::deleteDirectory($this->folder);
    }
});

$pages = [
    'refund.md' => ["## Your money back\n\nAsk for a **refund** <script>alert(1)</script>", ['headings' => ['Shop', 'Your money back'], 'url' => '/help/refund', 'lang' => 'en']],
    'hours.md' => ['We open at nine.', ['title' => 'Opening hours', 'lang' => 'en']],
    'geld.md' => ['Geld: money, money.', ['path' => 'de/geld.md', 'lang' => 'de']],
];

it('is off until an index is listed', function () {
    expect(Route::has('lodestone.chat.ask'))->toBeFalse();
    $this->postJson('/lodestone-chat/shop', ['question' => 'x'])->assertNotFound();
    Blade::render('<x-lodestone::chat index="shop" />');
})->throws(Exception::class, "Add it to 'indexes' under 'chat'");

it('answers with the closest pieces, safely', function () use ($pages) {
    useChat(['results' => 2]);
    buildChat($pages);

    $html = $this->postJson('/lodestone-chat/shop', ['question' => 'Can I get a refund?'])->assertOk()->json('html');

    expect($html)->toContain('Your money back')->toContain('<strong>refund</strong>')->toContain('href="/help/refund"')->toContain('geld.md')
        ->and($html)->not->toContain('<script')->not->toContain('We open at nine')
        ->and(substr_count($html, 'Your money back'))->toBe(1); // not again as a heading of the text

    expect($this->postJson('/lodestone-chat/shop', ['question' => 'When do you open?'])->json('html'))->toContain('Opening hours');
});

it('can hide weak matches, and says when nothing is left', function () use ($pages) {
    useChat(['min_similarity' => 0.9]);
    buildChat($pages);

    expect($this->postJson('/lodestone-chat/shop', ['question' => 'refund'])->json('html'))->not->toContain('We open at nine')
        ->and($this->postJson('/lodestone-chat/shop', ['question' => 'Who are you?'])->json('html'))->toContain('I found nothing');
});

it('lets the index decide what is found and how it looks', function () use ($pages) {
    useChat(indexes: ['shop' => EnglishIndex::class]);
    buildChat($pages);

    $html = $this->postJson('/lodestone-chat/shop', ['question' => 'cash?'])->json('html');
    expect($html)->toContain('Page refund.md')->not->toContain('geld')->not->toContain('javascript:')
        ->and(strpos($html, 'refund.md'))->toBeLessThan(strpos($html, 'hours.md'));
});

it('does not show rows that the model hides', function () use ($pages) {
    useChat(indexes: ['shop' => NoticeIndex::class]);
    buildChat($pages);
    Notice::where('source_key', 'refund.md')->first()->delete();

    expect($this->postJson('/lodestone-chat/shop', ['question' => 'refund'])->assertOk()->json('html'))->toContain('geld.md')->not->toContain('money back');
});

it('searches no index that is not listed, and checks the question', function () {
    useChat(['indexes' => ['shop']], ['shop' => ShopIndex::class, 'secret' => ShopIndex::class]);

    $this->postJson('/lodestone-chat/secret', ['question' => 'x'])->assertNotFound();
    $this->postJson('/lodestone-chat/shop', ['question' => ''])->assertStatus(422);
    $this->postJson('/lodestone-chat/shop', ['question' => str_repeat('x', 501)])->assertStatus(422);
    app(ChatSearch::class)->search('secret', 'x');
})->throws(InvalidArgumentException::class, 'may not search [secret]');

it('reports a problem without showing it', function () {
    needsExtension();
    useChat();
    Exceptions::fake();
    config(['lodestone.extension_path' => getenv('LODESTONE_EXTENSION_PATH'), 'database.connections.vectors' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

    $this->postJson('/lodestone-chat/shop', ['question' => 'x'])->assertStatus(503)->assertDontSee('vector:build');
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'vector:build shop --swap'));
});

it('uses the path and middleware you choose, and limits requests by default', function () {
    useChat(['path' => 'help/chat', 'middleware' => ['web', 'auth']]);
    $this->postJson('/help/chat/shop', ['question' => 'x'])->assertUnauthorized();
    $this->get('/help/chat/script')->assertOk(); // holds nothing private
    expect((require __DIR__.'/../../config/lodestone.php')['chat']['middleware'])->toBe(['web', 'throttle:30,1']);
});

it('serves its script and style so that browsers keep them', function (string $name, string $type) {
    useChat();
    $response = $this->get("/lodestone-chat/{$name}")->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith($type)->and($response->headers->get('Cache-Control'))->toContain('immutable');
})->with([['script', 'text/javascript'], ['style', 'text/css']]);

it('shows the chat in place, or behind a button', function () {
    useChat();

    $inPlace = Blade::render('<x-lodestone::chat index="shop" class="mine" id="help" :examples="[\'Is it <free>?\']" />');
    expect($inPlace)->toContain('data-lodestone-chat="/lodestone-chat/shop"')->toContain('lodestone-chat mine')->toContain('id="help"')
        ->toContain('Is it &lt;free&gt;?')->not->toContain('lodestone-chat__toggle')->not->toContain(' hidden')->not->toContain('__header')
        ->not->toContain('style="'); // strict content security policies forbid it

    $floating = Blade::render('<x-lodestone::chat index="shop" floating title="Help" />');
    expect($floating)->toContain('lodestone-chat--bottom-left')->toContain('lodestone-chat__plus')->toContain('role="dialog" hidden')->toContain('>Help</div>');
});

it('takes your own icon, welcome, position and place', function () {
    useChat();
    $html = Blade::render('<x-lodestone::chat index="shop" floating position="bottom-right"><x-slot:icon><i>?</i></x-slot:icon><b>Hello</b></x-lodestone::chat>');

    expect($html)->toContain('lodestone-chat--bottom-right')->toContain('<i>?</i>')->toContain('<b>Hello</b>')->not->toContain('__plus');
    Blade::render('<x-lodestone::chat index="shop" floating position="top" />');
})->throws(Exception::class, 'cannot be placed at [top]');

it('loads its files once for several chats, also with the directive', function () {
    useChat();
    $html = Blade::render("<x-lodestone::chat index=\"shop\" /> @lodestoneChat('shop', floating: true, title: 'Ask us')");

    expect(substr_count($html, '<script'))->toBe(1)->and(substr_count($html, 'data-lodestone-chat='))->toBe(2)->and($html)->toContain('Ask us')->toContain('--floating');
});

it('makes safe html of any text', function (string $text) {
    expect((string) Markdown::toHtml($text))->not->toMatch('/<(script|img|a|iframe|svg)\b|<[^>]+\son\w+=/i');
})->with(['<img src=x onerror=alert(1)>', '[x](javascript:alert(1))', '![x](https://evil.test/x.png)', '<iframe src=x>', '<svg/onload=alert(1)>', '**<b onclick=x>y</b>**']);

it('links only to the web and to this site', function (?string $url, bool $kept) {
    expect((new ChatResult('a', 'b', $url))->url)->toBe($kept ? $url : null);
})->with([['https://a.test/x', true], ['/help', true], [null, false], ['//evil.test', false], ['/\\evil.test', false], ['javascript:alert(1)', false], ['data:text/html,x', false]]);
