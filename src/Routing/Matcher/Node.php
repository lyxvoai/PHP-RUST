<?php

declare(strict_types=1);

namespace Lyxvo\Routing\Matcher;

/** @internal */
final class Node
{
    /** @var array<string, Node> */
    public array $statics = [];

    /** @var array<string, array{0: string, 1: ParamKind, 2: Node}> keyed by ParamKind value, sorted by priority */
    public array $params = [];

    /** @var array{0: string, 1: array<string, int>}|null */
    public ?array $catchAll = null;

    /** @var array<string, int> method => route id */
    public array $handlers = [];
}
