<?php

declare(strict_types=1);

namespace PresetSite\Drawer;

use PresetSite\Drawings\DrawMode;
use PresetSite\Drawings\DrawSeal;
use PresetSite\Host\SiteLog;
use PresetSite\Http\WebRequest;
use Site\Http\Response;
use Throwable;

/**
 * Lets the site's own request in, and answers it with what the drawing made.
 *
 * Whatever goes wrong while drawing is written down by the kind of error alone, since its words can
 * hold the stranger's own.
 */
final readonly class DrawerDoor
{
    public function __construct(
        private string $root,
        private int $now,
    ) {}

    public function answer(WebRequest $request): Response
    {
        if (!$request->isPost() || strlen($request->body) > DrawSeal::MAX_BYTES || !DrawSeal::of($this->root)->isGood($request, $this->now)) {
            return self::json(403, ['problems' => []]);
        }
        try {
            return self::json(200, DrawerFactory::create($this->root . '/' . DrawerFactory::FOLDER)->draw($request->body, DrawMode::tryFrom($request->header(DrawSeal::MODE)) ?? DrawMode::Whole));
        } catch (Throwable $error) {
            (new SiteLog($this->root, $this->now))->write('A preset could not be drawn: ' . $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . '.');

            return self::json(500, ['problems' => []]);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(int $status, array $data): Response
    {
        return new Response($status, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
    }
}
