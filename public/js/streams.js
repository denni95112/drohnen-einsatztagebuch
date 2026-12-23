/*
 * Embedded live streams (log page and situation monitor).
 * Streams.sync(container, streams) shows exactly these streams and leaves running ones untouched,
 * because a frame that is moved or created again would interrupt the picture.
 */
window.Streams = (function () {
    'use strict';

    function tile(stream) {
        const figure = document.createElement('figure');
        figure.className = 'stream';
        figure.dataset.id = stream.id;
        const frame = document.createElement('iframe');
        frame.title = `Livestream ${stream.name}`;
        frame.allow = 'autoplay; fullscreen; picture-in-picture';
        frame.referrerPolicy = 'no-referrer'; // the address of the monitor contains a token
        // Without allow-top-navigation: the other page must not replace this one
        frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-popups');
        frame.src = stream.url;
        const caption = document.createElement('figcaption');
        const name = document.createElement('strong');
        name.textContent = stream.name;
        const reload = document.createElement('button');
        reload.type = 'button';
        reload.className = 'btn btn-small';
        reload.textContent = 'Neu laden';
        reload.setAttribute('aria-label', `Stream ${stream.name} neu laden`);
        reload.addEventListener('click', () => { frame.src = stream.url; });
        caption.append(name, reload);
        figure.append(caption, frame);
        return figure;
    }

    function sync(container, streams) {
        const wanted = new Map(streams.map(stream => [String(stream.id), stream]));
        [...container.children].forEach(figure => {
            if (!wanted.delete(figure.dataset.id)) figure.remove();
        });
        container.append(...[...wanted.values()].map(tile));
        container.dataset.count = container.children.length;
    }

    return { sync };
})();
