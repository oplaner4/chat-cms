<?php

declare(strict_types=1);

// Frozen copy of the demo taken when this fixture was added. Update it only when a core test needs it; it is not
// the fork's site (that is app/schema.php).

// The content model of the site. Edit it to fit your site; templates live in app/templates/.
// Field types: string, markdown, media, number, integer, boolean, object, array.
return [
    'types' => [
        'page' => [
            'kind' => 'page',
            'template' => 'page.html.twig',
            'fields' => [
                'title' => ['type' => 'string', 'maxLength' => 120],
                'description' => ['type' => 'string', 'maxLength' => 160],
                'blocks' => ['type' => 'array', 'items' => ['blocks' => ['hero', 'text', 'gallery', 'cta', 'columns']]],
            ],
            'required' => ['title', 'description', 'blocks'],
        ],
        'settings' => [
            'kind' => 'singleton',
            'fields' => [
                'siteName' => ['type' => 'string', 'maxLength' => 80],
                'menu' => ['type' => 'array', 'maxItems' => 12, 'items' => [
                    'type' => 'object',
                    'fields' => [
                        'label' => ['type' => 'string', 'maxLength' => 40],
                        'href' => ['type' => 'string', 'format' => 'url'],
                    ],
                    'required' => ['label', 'href'],
                ]],
                'footer' => ['type' => 'markdown'],
            ],
            'required' => ['siteName', 'menu', 'footer'],
        ],
        'guidelines' => [
            'kind' => 'singleton',
            'write_role' => 'publisher',
            'fields' => ['text' => ['type' => 'markdown']],
            'required' => ['text'],
        ],
    ],
    'blocks' => [
        'hero' => [
            'fields' => [
                'title' => ['type' => 'string', 'maxLength' => 120],
                'subtitle' => ['type' => 'string', 'maxLength' => 240],
                'image' => ['type' => 'media'],
            ],
            'required' => ['title'],
        ],
        'text' => [
            'fields' => ['body' => ['type' => 'markdown']],
            'required' => ['body'],
        ],
        'gallery' => [
            'fields' => ['images' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 24, 'items' => ['type' => 'media']]],
            'required' => ['images'],
        ],
        'cta' => [
            'fields' => [
                'label' => ['type' => 'string', 'maxLength' => 60],
                'href' => ['type' => 'string', 'format' => 'url'],
            ],
            'required' => ['label', 'href'],
        ],
        'columns' => [
            'fields' => ['columns' => ['type' => 'array', 'minItems' => 2, 'maxItems' => 3, 'items' => [
                'type' => 'object',
                'fields' => [
                    'heading' => ['type' => 'string', 'maxLength' => 80],
                    'body' => ['type' => 'markdown'],
                ],
                'required' => ['body'],
            ]]],
            'required' => ['columns'],
        ],
    ],
];
