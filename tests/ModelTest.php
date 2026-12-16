<?php
/**
 * ModelTest.php - PHPUnit tests for Model
 *
 * Covers controller injection of one or more DataSources, default-source CRUD,
 * and named-source queries.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\Config;
use Paheon\MeowBase2\Container;
use Paheon\MeowBase2\DataSource\Adapter\ArraySourceAdapter;
use Paheon\MeowBase2\DataSource\DataSource;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Model\Model;
use PHPUnit\Framework\TestCase;

final class ModelTest extends TestCase {

    public function testEmptySubclassCrudUsesInjectedDataSource(): void {
        $meow = $this->meow();
        $posts = $this->source($meow, [
            ['id' => 1, 'title' => 'Hello'],
        ]);
        $model = new BlogPost($meow, $posts);

        self::assertSame('default', $model->defaultSource);
        self::assertSame($posts, $model->getDataSource());
        self::assertSame('Hello', $model->find(['id' => 1])['title'] ?? null);
        self::assertCount(1, $model->select());

        self::assertTrue($model->insert(['id' => 2, 'title' => 'World']));
        self::assertCount(2, $model->select());

        self::assertSame(1, $model->update(['id' => 1], ['title' => 'Hi']));
        self::assertSame('Hi', $model->find(['title' => 'Hi'])['title'] ?? null);
        self::assertSame(0, $model->update(['id' => 99], ['title' => 'Missing']));

        self::assertSame(1, $model->delete(['id' => 2]));
        self::assertNull($model->find(['id' => 2]));
        self::assertSame(0, $model->delete(['id' => 2]));
        self::assertCount(1, $model->select());
    }

    public function testControllerCanInjectSeveralDataSources(): void {
        $meow = $this->meow();
        $posts = $this->source($meow, [
            ['id' => 1, 'title' => 'Hello'],
        ]);
        $authors = $this->source($meow, [
            ['id' => 7, 'name' => 'Ada'],
        ]);

        $controller = new class($meow) {
            public function __construct(private MeowBase $meow) {
            }

            public function make(DataSource $posts, DataSource $authors): BlogPost {
                return new BlogPost($this->meow, [
                    'posts' => $posts,
                    'authors' => $authors,
                ]);
            }
        };

        $model = $controller->make($posts, $authors);

        self::assertSame('posts', $model->defaultSource);
        self::assertSame($posts, $model->getDataSource('posts'));
        self::assertSame($authors, $model->getDataSource('authors'));
        self::assertSame('Hello', $model->find(['id' => 1])['title'] ?? null);
        self::assertNull($model->find(['id' => 7]));
        self::assertSame('Ada', $model->find(['id' => 7], 'authors')['name'] ?? null);

        self::assertTrue($model->insert(['id' => 8, 'name' => 'Grace'], 'authors'));
        self::assertCount(1, $model->select());
        self::assertCount(2, $model->select('authors'));
    }

    public function testDefaultSourceCanBeChosenBySubclass(): void {
        $meow = $this->meow();
        $posts = $this->source($meow, [['id' => 1, 'title' => 'Hello']]);
        $authors = $this->source($meow, [['id' => 7, 'name' => 'Ada']]);

        $model = new AuthorFirst($meow, [
            'posts' => $posts,
            'authors' => $authors,
        ]);

        self::assertSame('authors', $model->defaultSource);
        self::assertSame($authors, $model->getDataSource());
        self::assertSame('Ada', $model->find(['id' => 7])['name'] ?? null);
    }

    public function testPrimaryKeyAndSchemaStayOnTheDataSource(): void {
        $meow = $this->meow();
        $members = new DataSource($meow, new ArraySourceAdapter([
            ['member_id' => 3, 'member_name' => 'Ada'],
        ]), [
            'member_id' => ['source' => 'member_id', 'type' => 'int'],
            'name' => ['source' => 'member_name', 'type' => 'string'],
        ]);

        $model = new Member($meow, $members);

        self::assertSame('Ada', $model->find(['member_id' => 3])['name'] ?? null);
        self::assertSame(1, $model->update(['member_id' => 3], ['name' => 'Grace']));
        self::assertSame('Grace', $model->find(['name' => 'Grace'])['name'] ?? null);
    }

    public function testRejectsMissingSources(): void {
        $meow = $this->meow();

        $this->expectException(\InvalidArgumentException::class);
        new BlogPost($meow, []);
    }

    public function testRejectsUnknownSourceName(): void {
        $model = new BlogPost($this->meow(), $this->source($this->meow()));

        $this->expectException(\InvalidArgumentException::class);
        $model->getDataSource('missing');
    }

    public function testRunFiresModelEvents(): void {
        $meow = $this->meow();
        $seen = [];
        $meow->registerEvent('onModelRunBegin', static function () use (&$seen): void {
            $seen[] = 'begin';
        });
        $meow->registerEvent('onModelRunEnd', static function () use (&$seen): void {
            $seen[] = 'end';
        });

        (new BlogPost($meow, $this->source($meow)))->run();

        self::assertSame(['begin', 'end'], $seen);
    }

    public function testMergeBuildsAPartialView(): void {
        $meow = $this->meow();
        $posts = $this->source($meow, [
            ['id' => 1, 'title' => 'Hello', 'author_id' => 7],
            ['id' => 2, 'title' => 'World', 'author_id' => 8],
        ]);
        $authors = $this->source($meow, [
            ['id' => 7, 'name' => 'Ada'],
            ['id' => 8, 'name' => 'Grace'],
        ]);
        $model = new BlogPost($meow, [
            'posts' => $posts,
            'authors' => $authors,
        ]);

        $view = $model->merge('posts', function (array $row, Model $model): array {
            $author = $model->getDataSource('authors')->get(null, ['id' => $row['author_id']]);
            return [
                'title' => $row['title'],
                'author_name' => is_array($author) ? $author['name'] : null,
            ];
        }, ['id' => 1]);

        self::assertSame([
            ['title' => 'Hello', 'author_name' => 'Ada'],
        ], $view);
    }

    public function testMergeRejectsANonArrayRow(): void {
        $model = new BlogPost($this->meow(), $this->source($this->meow(), [
            ['id' => 1, 'title' => 'Hello'],
        ]));

        $this->expectException(\InvalidArgumentException::class);
        $model->merge('default', static fn (array $row): string => $row['title']);
    }

    private function meow(): MeowBase {
        $container = new Container();
        return new MeowBase($container, $container->get(Config::class), [], false);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function source(MeowBase $meow, array $rows = []): DataSource {
        return new DataSource($meow, new ArraySourceAdapter($rows));
    }
}

class BlogPost extends Model {
}

class AuthorFirst extends Model {
    protected string $defaultSource = 'authors';
}

class Member extends Model {
}
