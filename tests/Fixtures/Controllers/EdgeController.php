<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures\Controllers;

use Lyxvo\Http\EdgeCache;
use Lyxvo\Http\Response;
use Lyxvo\Routing\Attribute\Cache;
use Lyxvo\Routing\Attribute\Get;
use Lyxvo\Routing\Attribute\Post;
use Lyxvo\Routing\Attribute\Prefix;

#[Prefix('/edge')]
#[Cache(ttl: 30, tags: ['catalog'])]
final class EdgeController
{
    #[Get('/list')]
    public function list(): string
    {
        return 'list';
    }

    #[Get('/lang')]
    #[Cache(ttl: 5, tags: ['lang'], vary: ['accept-language'])]
    public function lang(): string
    {
        return 'lang';
    }

    #[Get('/manual')]
    public function manual(): Response
    {
        return Response::text('manual')->cacheAtEdge(10, ['m']);
    }

    #[Post('/save')]
    public function save(EdgeCache $edge): string
    {
        $edge->purge('catalog', 'Lang');
        return 'saved';
    }
}
