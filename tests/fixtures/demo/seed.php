<?php

declare(strict_types=1);

// Frozen copy of the demo taken when this fixture was added. Update it only when a core test needs it; it is not
// the fork's site (that is app/seed.php).

/**
 * The content a fresh site starts with: a list of ['type' => ..., 'id' => ..., 'data' => [...]]; it must fit
 * schema.php.
 */
return [
    ['type' => 'settings', 'id' => 'settings', 'data' => [
        'siteName' => 'My new site',
        'menu' => [
            ['label' => 'Home', 'href' => '/'],
            ['label' => 'About', 'href' => '/about/'],
        ],
        'footer' => 'Made with chat-cms. Edit this footer in the site settings.',
    ]],
    ['type' => 'guidelines', 'id' => 'guidelines', 'data' => [
        'text' => <<<'MD'
            - Write in plain language for the reader, not for us: short sentences, everyday words.
            - Keep paragraphs short and lead with the most important point.
            - Use descriptive link text that says where the link goes, never "click here".
            - Give every image alt text that describes what it shows.
            - Ask before publishing: show the changes and get a yes first.
            MD,
    ]],
    ['type' => 'page', 'id' => 'home', 'data' => [
        'slug' => '',
        'title' => 'Home',
        'description' => 'Welcome to the new site.',
        'blocks' => [
            ['type' => 'hero', 'title' => 'Welcome to your new site', 'subtitle' => 'Every word on this site can be changed from a chat.'],
            ['type' => 'text', 'body' => "This is the home page. Ask your assistant to rewrite it, add sections or create new pages.\n\nChanges stay in a **draft** until you publish them, and every published version can be restored."],
            ['type' => 'cta', 'label' => 'Learn more about us', 'href' => '/about/'],
        ],
    ]],
    ['type' => 'page', 'id' => 'about', 'data' => [
        'slug' => 'about',
        'title' => 'About',
        'description' => 'Who we are and what we do.',
        'blocks' => [
            ['type' => 'text', 'body' => 'Tell your visitors who you are, what you do and how to reach you.'],
            ['type' => 'columns', 'columns' => [
                ['heading' => 'What we do', 'body' => 'Describe your work in a few sentences.'],
                ['heading' => 'Get in touch', 'body' => 'Add an email address or phone number here.'],
            ]],
        ],
    ]],
];
