<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Fixtures\Controllers;

use Lyxvo\Http\HttpException;
use Lyxvo\Http\Request;
use Lyxvo\Http\Response;
use Lyxvo\Routing\Attribute\Delete;
use Lyxvo\Routing\Attribute\Get;
use Lyxvo\Routing\Attribute\Middleware;
use Lyxvo\Routing\Attribute\Post;
use Lyxvo\Routing\Attribute\Prefix;
use Lyxvo\Tests\Fixtures\OrderStatus;
use Lyxvo\Tests\Fixtures\RequireToken;
use Lyxvo\Tests\Fixtures\Counter;
use Lyxvo\Tests\Fixtures\CreateOrder;

#[Prefix('/orders', name: 'orders.')]
final class OrderController
{
    public function __construct(private readonly Counter $counter)
    {
    }

    /** @return array<string, mixed> */
    #[Get('/{id:int}', name: 'show')]
    public function show(int $id): array
    {
        return ['id' => $id, 'type' => get_debug_type($id)];
    }

    /** @return array<string, string> */
    #[Get('/status/{status}', name: 'status')]
    public function status(OrderStatus $status): array
    {
        return ['status' => $status->value];
    }

    #[Post('/', name: 'create')]
    public function create(Request $request): Response
    {
        $name = $request->input('name');
        if (!is_string($name) || $name === '') {
            throw new HttpException(422, 'name is required');
        }
        return Response::json(['name' => $name, 'count' => $this->counter->next()], 201);
    }

    #[Delete('/{id:int}', name: 'delete'), Middleware(RequireToken::class)]
    public function delete(int $id): null
    {
        return null;
    }

    /** @return array<string, mixed> */
    #[Post('/validated')]
    public function validated(CreateOrder $input): array
    {
        return ['item' => $input->item, 'qty' => $input->qty, 'status' => $input->status->value, 'gift' => $input->gift, 'city' => $input->address?->city];
    }

    #[Get('/boom')]
    public function boom(): never
    {
        throw new \RuntimeException('secret detail');
    }

    #[Get('/echo')]
    public function echoes(): string
    {
        echo 'printed ';
        return 'returned';
    }
}
