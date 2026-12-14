<?php

return [
    /*
    | Defaults for rendering a document as HTML.
    */
    'html' => [
        // Wrap the output in <div class="pmd">.
        'wrap' => true,

        // Added to every heading level, so that a document's # becomes <h2> with 1.
        'heading_offset' => 0,

        // Links with another scheme are rendered as text. Internal #links always work.
        'allowed_schemes' => ['http', 'https', 'mailto', 'tel'],

        // Without page layout a page reference has no page number to show.
        'page_ref_label' => '→',
    ],
];
