<?php

declare(strict_types=1);

return [
    'types' => [
        'page' => ['kind' => 'page', 'template' => 'page.html.twig',
            'fields' => ['title' => ['type' => 'string', 'maxLength' => 120],
                'description' => ['type' => 'string', 'maxLength' => 160],
                'blocks' => ['type' => 'array', 'items' => ['blocks' => ['hero', 'text', 'cta']]]],
            'required' => ['title', 'description', 'blocks']],
        'settings' => ['kind' => 'singleton',
            'fields' => ['siteName' => ['type' => 'string'],
                'menu' => ['type' => 'array', 'items' => ['type' => 'object',
                    'fields' => ['label' => ['type' => 'string'], 'href' => ['type' => 'string', 'format' => 'url']],
                    'required' => ['label', 'href']]]],
            'required' => ['siteName']],
        'guidelines' => ['kind' => 'singleton', 'write_role' => 'publisher',
            'fields' => ['text' => ['type' => 'markdown']],
            'required' => ['text']],
    ],
    'blocks' => [
        'hero' => ['fields' => ['title' => ['type' => 'string'], 'image' => ['type' => 'media']], 'required' => ['title']],
        'text' => ['fields' => ['body' => ['type' => 'markdown']], 'required' => ['body']],
        'cta' => ['fields' => ['label' => ['type' => 'string'], 'href' => ['type' => 'string', 'format' => 'url']], 'required' => ['label', 'href']],
    ],
];
