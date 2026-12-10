/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 *
 * @since   __DEPLOY_VERSION__
 */

/* globals L */

/**
 * The member map: the directory's members as pins on OpenStreetMap.
 *
 * The page hands over its pins in the `com_cwmconnect.map` script options,
 * already limited to what the viewer may see. Each pin is one address with
 * everyone who lives there. Nearby pins cluster until the map is zoomed in.
 *
 * Every popup is built with createElement and textContent: names and
 * addresses come from Planning Center and are never parsed as HTML.
 */
((document, Joomla) => {
    'use strict';

    const el = (tag, className, text) => {
        const node = document.createElement(tag);

        if (className) {
            node.className = className;
        }

        if (text) {
            node.textContent = text;
        }

        return node;
    };

    const memberRow = (member) => {
        const row = el('div', 'd-flex align-items-center gap-2 mb-2');

        if (member.photo) {
            const img = el('img', 'rounded flex-shrink-0');

            img.src = member.photo;
            img.alt = '';
            img.width = 48;
            img.height = 48;
            img.loading = 'lazy';
            img.style.objectFit = 'cover';
            row.appendChild(img);
        }

        const details = el('div');
        const link = el('a', 'fw-bold', member.name);

        link.href = member.url;
        details.appendChild(link);

        if (member.position) {
            details.appendChild(el('div', 'small text-muted', member.position));
        }

        if (member.household) {
            details.appendChild(el('div', 'small text-muted', member.household));
        }

        row.appendChild(details);

        return row;
    };

    const popup = (pin, text) => {
        const box = el('div', 'cwmconnect-map-popup');

        box.style.maxHeight = '320px';
        box.style.overflowY = 'auto';

        pin.members.forEach((member) => box.appendChild(memberRow(member)));

        if (pin.address) {
            box.appendChild(el('div', 'small mt-1', pin.address));
        }

        const directions = el('a', 'small', text.directions);

        directions.href = `https://www.google.com/maps/dir/?api=1&destination=${pin.lat},${pin.lng}`;
        directions.target = '_blank';
        directions.rel = 'noopener noreferrer';
        box.appendChild(directions);

        return box;
    };

    const init = () => {
        const container = document.getElementById('cwmconnect-member-map');
        const options = Joomla.getOptions('com_cwmconnect.map');

        if (!container || !options || typeof L === 'undefined') {
            return;
        }

        const pins = Array.isArray(options.pins) ? options.pins : [];
        const map = L.map(container, { scrollWheelZoom: false });

        L.tileLayer(options.tiles, {
            maxZoom: 19,
            attribution: options.attribution,
        }).addTo(map);

        const cluster = typeof L.markerClusterGroup === 'function'
            ? L.markerClusterGroup({ showCoverageOnHover: false, maxClusterRadius: 40 })
            : L.layerGroup();

        pins.forEach((pin) => {
            const marker = L.marker([pin.lat, pin.lng], {
                title: pin.members.map((member) => member.name).join(', '),
            });

            marker.bindPopup(() => popup(pin, options.text || {}), { maxWidth: 300 });
            cluster.addLayer(marker);
        });

        map.addLayer(cluster);

        if (pins.length) {
            map.fitBounds(L.latLngBounds(pins.map((pin) => [pin.lat, pin.lng])), {
                padding: [30, 30],
                maxZoom: 15,
            });
        } else if (options.centre) {
            map.setView(options.centre, 11);
        } else {
            map.setView([0, 0], 2);
        }

        // Scroll-wheel zoom waits for a click, so scrolling the page past the
        // map doesn't zoom it by accident.
        map.once('focus click', () => map.scrollWheelZoom.enable());
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})(document, Joomla);
