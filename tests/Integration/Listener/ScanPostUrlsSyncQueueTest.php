<?php

namespace Ekumanov\LinkPreview\Tests\Integration\Listener;

use Ekumanov\LinkPreview\Http\UrlValidator;
use Ekumanov\LinkPreview\Job\FetchPreviewJob;
use Ekumanov\LinkPreview\Listener\ScanPostUrls;
use Ekumanov\LinkPreview\Listener\UrlExtractor;
use Ekumanov\LinkPreview\LocalDiscussion\LocalDiscussionResolver;
use Ekumanov\LinkPreview\Preview;
use Ekumanov\LinkPreview\RateLimit\UrlSubmissionLimiter;
use Ekumanov\LinkPreview\Settings\SettingsRepository;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Cache\ArrayStore;
use Illuminate\Container\Container;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SyncQueue;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * Covers the queue-driver branch in {@see ScanPostUrls} — the behaviour that
 * decides what happens to an external link the instant a post is saved.
 *
 * The contract under test:
 *
 *   - On Flarum's default `sync` queue, the listener must NOT dispatch the
 *     fetch job inline. A SyncQueue runs jobs synchronously, so dispatching
 *     here would block the post-save HTTP request on a ≤10 s remote fetch.
 *     Instead the listener leaves a placeholder row (retrieved_at = NULL) for
 *     the 5-minute scheduled sweep to pick up, where blocking is harmless.
 *
 *   - On any other (async) queue, the job IS pushed so a worker fetches it.
 *
 * In both cases the post-save path materialises the preview row + post pivot
 * synchronously, so the serializer can emit a pending placeholder right away.
 *
 * This is a real integration test — the actual listener, the real UrlExtractor
 * / UrlSubmissionLimiter / LocalDiscussionResolver, real Eloquent models, and a
 * real SQLite database. Only the queue (the thing we're asserting on) and the
 * settings backend (so defaults apply) are doubles.
 */
final class ScanPostUrlsSyncQueueTest extends TestCase
{
    private Capsule $capsule;
    private ConnectionInterface $db;

    protected function setUp(): void
    {
        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        // Make this the connection Eloquent (and therefore Preview) resolves.
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $this->db = $this->capsule->getConnection();
        $this->createSchema();
    }

    public function test_sync_queue_defers_fetch_and_leaves_a_placeholder(): void
    {
        $url = 'https://other.example.org/article';

        // A SyncQueue subclass — instanceof SyncQueue is true, so the listener
        // takes the "no async worker" branch. push() must never be reached;
        // if it were, the fetch would run inline and block the request.
        $queue = $this->createMock(SyncQueue::class);
        $queue->expects($this->never())->method('push');

        $this->makeListener($queue)->handle($this->postedEventWithLink($url));

        $preview = Preview::query()->where('url', $url)->first();
        $this->assertNotNull($preview, 'a preview placeholder row should be created at post time');
        $this->assertNull(
            $preview->retrieved_at,
            'on sync the fetch is deferred to the sweep, so retrieved_at must stay NULL'
        );

        $pivot = $this->db->table('ekumanov_link_preview_post')
            ->where('post_id', 4242)
            ->where('preview_id', $preview->id)
            ->first();
        $this->assertNotNull($pivot, 'the post↔preview pivot row should be written synchronously');
    }

    public function test_async_queue_dispatches_the_fetch_job(): void
    {
        $url = 'https://other.example.org/article';

        // Any queue that is NOT a SyncQueue: the listener pushes the job for a
        // worker to pop. (createMock on the interface is not a SyncQueue.)
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->once())
            ->method('push')
            ->with($this->isInstanceOf(FetchPreviewJob::class));

        $this->makeListener($queue)->handle($this->postedEventWithLink($url));

        $preview = Preview::query()->where('url', $url)->first();
        $this->assertNotNull($preview);
        $this->assertNull(
            $preview->retrieved_at,
            'the worker, not the request thread, sets retrieved_at — it is NULL until then'
        );
    }

    /**
     * A new discussion's first post is created inside the discussion's DB
     * transaction (core DiscussionResource::saveModel), so Posted fires — and
     * the preview row is inserted — before anything is committed. A job pushed
     * to Redis right there can be popped by an idle worker within
     * milliseconds, find no row, and exit as if it had been deleted: the card
     * then waits for the 5-minute sweep (seen live on a held first post).
     * The push must wait for the commit.
     */
    public function test_inside_a_transaction_the_job_is_queued_only_after_commit(): void
    {
        $url = 'https://other.example.org/new-discussion-link';
        $queue = $this->transactionAwareQueue();

        $this->db->transaction(function () use ($queue, $url) {
            $this->makeListener($queue)->handle($this->postedEventWithLink($url));

            $this->assertSame([], $queue->pushed, 'nothing may reach the queue before the row it names is committed');
        });

        $this->assertCount(1, $queue->pushed, 'the fetch is queued once the transaction commits');
        $this->assertInstanceOf(FetchPreviewJob::class, $queue->pushed[0]);
        $this->assertNotNull(Preview::find($queue->pushed[0]->previewId), 'the job names a row the worker can see');
    }

    public function test_a_rolled_back_post_queues_no_fetch(): void
    {
        $queue = $this->transactionAwareQueue();

        try {
            $this->db->transaction(function () use ($queue) {
                $this->makeListener($queue)->handle($this->postedEventWithLink('https://other.example.org/rolled-back'));
                throw new \RuntimeException('post save failed');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $queue->pushed, 'a job for a row that was never committed must not be queued');
    }

    /**
     * A real Illuminate queue (pushes go through enqueueUsing(), as Redis
     * does) wired to a real transactions manager, the way Flarum core binds
     * `db.transactions` (flarum/framework#4787).
     */
    private function transactionAwareQueue(): NullQueue
    {
        $manager = new DatabaseTransactionsManager();
        $this->db->setTransactionManager($manager);

        $container = new Container();
        $container->instance('db.transactions', $manager);

        $queue = new class extends NullQueue {
            /** @var list<object> */
            public array $pushed = [];

            public function push($job, $data = '', $queue = null)
            {
                return $this->enqueueUsing($job, 'payload', $queue, null, function () use ($job) {
                    $this->pushed[] = $job;
                });
            }
        };
        $queue->setContainer($container);

        return $queue;
    }

    public function test_an_existing_fresh_preview_is_linked_without_charge_or_fetch(): void
    {
        $url = 'https://other.example.org/already-previewed';
        $this->seedFreshPreview($url);

        $queue = $this->createMock(Queue::class);
        $queue->expects($this->never())->method('push');

        $cache = new CacheRepository(new ArrayStore());
        $this->makeListener($queue, $cache)->handle($this->postedEventWithLink($url));

        $this->assertPivotFor($url);
        $this->assertSame(0, (int) $cache->get('linkpreview.rl.1', 0), 'a URL that needs no fetch must not burn the allowance');
    }

    public function test_an_existing_preview_is_linked_even_when_the_allowance_is_spent(): void
    {
        // Before: every URL was charged, and those over the allowance were
        // dropped before the pivot insert — so a post never got the card that
        // already existed for its link.
        $url = 'https://other.example.org/already-previewed';
        $this->seedFreshPreview($url);

        $queue = $this->createMock(Queue::class);
        $queue->expects($this->never())->method('push');

        $cache = new CacheRepository(new ArrayStore());
        $cache->put('linkpreview.rl.1', 10000, 3600); // allowance long gone

        $this->makeListener($queue, $cache)->handle($this->postedEventWithLink($url));

        $this->assertPivotFor($url);
    }

    private function seedFreshPreview(string $url): void
    {
        $this->db->table('ekumanov_link_previews')->insert([
            'url' => $url,
            'url_hash' => sha1($url, true),
            'http_status' => 200,
            'created_at' => date('Y-m-d H:i:s'),
            'retrieved_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function assertPivotFor(string $url): void
    {
        $preview = Preview::query()->where('url', $url)->first();
        $this->assertNotNull($preview);
        $this->assertSame(1, Preview::query()->where('url', $url)->count(), 'no duplicate row');

        $pivot = $this->db->table('ekumanov_link_preview_post')
            ->where('post_id', 4242)
            ->where('preview_id', $preview->id)
            ->first();
        $this->assertNotNull($pivot, 'the existing preview must be linked to the post');
    }

    private function makeListener(Queue $queue, ?CacheRepository $cache = null): ScanPostUrls
    {
        // get() returns null for every key → SettingsRepository falls back to
        // its compiled-in defaults (30-day TTL, 20 URLs/hour, empty lists).
        $flarumSettings = $this->createMock(SettingsRepositoryInterface::class);
        $settings = new SettingsRepository($flarumSettings);

        // Forum base differs from the link's host, so the URL is NOT a self-link
        // and the listener reaches the queue branch we're testing.
        $resolver = new LocalDiscussionResolver('https://forum.example.com', $flarumSettings);
        $extractor = new UrlExtractor(new UrlValidator(), $settings, $resolver);
        $limiter = new UrlSubmissionLimiter($cache ?? new CacheRepository(new ArrayStore()), $settings);

        return new ScanPostUrls(
            $extractor,
            $limiter,
            $settings,
            $queue,
            $this->db,
            new NullLogger(),
            $resolver,
        );
    }

    private function postedEventWithLink(string $url): Posted
    {
        $actor = new User();
        $actor->id = 1;

        // A real CommentPost (so id / attributes behave), with formatContent()
        // overridden to return a fixed rendered body — avoids booting the
        // formatter while exercising the real extraction path. The constructor
        // is left as the parent's (array $attributes = []) so Eloquent's
        // internal `new static()` during model boot still works; the rendered
        // HTML is injected via a declared public property, which bypasses
        // Eloquent's attribute magic.
        $post = new class extends CommentPost {
            public string $renderedHtml = '';

            public function formatContent(?ServerRequestInterface $request = null): string
            {
                return $this->renderedHtml;
            }
        };
        $post->renderedHtml = '<p><a href="'.$url.'">'.$url.'</a></p>';
        $post->id = 4242;

        return new Posted($post, $actor);
    }

    private function createSchema(): void
    {
        $schema = $this->db->getSchemaBuilder();

        $schema->create('ekumanov_link_previews', function (Blueprint $table) {
            $table->increments('id');
            $table->string('url', 2048);
            $table->binary('url_hash')->nullable()->unique();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error', 255)->nullable();
            $table->text('opengraph')->nullable();
            $table->text('icons')->nullable();
            $table->text('fallback')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('retrieved_at')->nullable();
            $table->string('final_url', 2048)->nullable();
        });

        $schema->create('ekumanov_link_preview_post', function (Blueprint $table) {
            $table->unsignedInteger('preview_id');
            $table->unsignedInteger('post_id');
            $table->boolean('is_link')->default(true);
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->primary(['preview_id', 'post_id']);
        });
    }
}
