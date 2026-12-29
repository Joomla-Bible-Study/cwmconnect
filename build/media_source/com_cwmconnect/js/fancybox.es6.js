/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 *
 * @since   2.0.0
 */

/* globals Fancybox */

/**
 * Initialise Fancybox for member / household photos.
 *
 * The vendored @fancyapps/ui UMD build (loaded first via the
 * `com_cwmconnect.fancybox-vendor` asset) exposes the global `Fancybox`.
 * `Fancybox.bind()` delegates on the document, so it picks up every link
 * marked `[data-fancybox]` (rendered by the shared `photo` layout when
 * `linkFull` is set) — including any added to the page later. The link's
 * `href` is the full-resolution image and `data-caption` the member name.
 *
 * The caption is shown as text. Fancybox writes a string caption into the page
 * with `innerHTML`, and the browser has already decoded `data-caption`, so a
 * name holding markup would run as markup. the `formatCaption` option escapes it first.
 * `{` is escaped too, because Fancybox treats `{{...}}` in a caption as a
 * placeholder.
 *
 * Mirrors Proclaim's Fancybox integration so the lightbox looks and behaves
 * consistently across the CWM family of extensions.
 */
((document) => {
    'use strict';

    const ESCAPES = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        '\'': '&#39;',
        '{': '&#123;',
    };

    const escapeHtml = (text) => String(text).replace(/[&<>"'{]/g, (char) => ESCAPES[char]);

    const init = () => {
        if (typeof Fancybox === 'undefined') {
            return;
        }

        Fancybox.bind('[data-fancybox]', {
            backdropClick: 'close',
            // Captions belong to the Carousel Fancybox builds, so its option goes
            // under `Carousel`. Called as (carousel, slide); the string returned
            // goes in through innerHTML.
            Carousel: {
                formatCaption: (carousel, slide) => escapeHtml(slide.caption || ''),
            },
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(document);
