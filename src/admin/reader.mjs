const mathElements = new Set(('math semantics annotation mrow mfrac msqrt mroot mi mn mo mtext ms mspace mstyle merror mpadded mphantom menclose msub msup msubsup munder mover munderover mmultiscripts mprescripts none mtable mtr mtd').split(' '));

function mountFormula(root, source) {
    if (typeof source !== 'string' || !source.startsWith('<math>')) return;
    const parsed = new DOMParser().parseFromString(source, 'text/html');
    const math = parsed.body.firstElementChild;
    if (math?.localName !== 'math') return;
    for (const node of [math, ...math.querySelectorAll('*')]) {
        if (node.namespaceURI !== 'http://www.w3.org/1998/Math/MathML' || !mathElements.has(node.localName) || node.hasAttributes()) return;
    }
    math.setAttribute('display', 'block');
    root.replaceChildren(math);
}

function mountSocialIcon(root, paths) {
    const link = root.querySelector('a.wp-block-social-link-anchor');
    if (!link || !Array.isArray(paths) || !paths.length) return;
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('aria-hidden', 'true');
    for (const d of paths) {
        const path = document.createElementNS(svg.namespaceURI, 'path');
        path.setAttribute('d', d);
        svg.append(path);
    }
    link.prepend(svg);
}

function mountPlayer(root, src) {
    const wrapper = root.querySelector('.wp-block-embed__wrapper');
    if (!wrapper || typeof src !== 'string' || !/^https:\/\/(?:www\.youtube\.com\/embed\/[\w-]{11}|player\.vimeo\.com\/video\/\d+)$/.test(src)) return;
    const frame = document.createElement('iframe');
    frame.title = src.includes('youtube.com') ? 'YouTube video' : 'Vimeo video';
    frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
    frame.referrerPolicy = 'strict-origin-when-cross-origin';
    frame.allowFullscreen = true;
    frame.src = src;
    wrapper.replaceChildren(frame);
}

function mountTabs(root, { slotId, labels, active }) {
    const list = root.querySelector(':scope > .wp-block-tab-list');
    const panels = root.querySelectorAll(':scope > .wp-block-tab-panels > .wp-block-tab-panel');
    if (!list || !panels.length || !Array.isArray(labels) || panels.length !== labels.length) return;
    const select = index => {
        tabs.forEach((tab, i) => {
            tab.setAttribute('aria-selected', String(i === index));
            tab.tabIndex = i === index ? 0 : -1;
            panels[i].hidden = i !== index;
        });
    };
    const tabs = labels.map((label, i) => {
        const tab = document.createElement('button');
        const panel = panels[i];
        tab.type = 'button';
        tab.id = 'wm-tab-' + slotId + '-' + i;
        tab.textContent = label || 'Tab ' + (i + 1);
        tab.setAttribute('role', 'tab');
        panel.id ||= tab.id + '-panel';
        panel.tabIndex = 0;
        panel.setAttribute('role', 'tabpanel');
        panel.setAttribute('aria-labelledby', tab.id);
        tab.setAttribute('aria-controls', panel.id);
        tab.addEventListener('click', () => select(i));
        tab.addEventListener('keydown', event => {
            const step = getComputedStyle(list).direction === 'rtl' ? -1 : 1;
            let next;
            switch (event.key) {
                case 'Home': next = 0; break;
                case 'End': next = tabs.length - 1; break;
                case 'ArrowRight': next = i + step; break;
                case 'ArrowLeft': next = i - step; break;
                default: return;
            }
            event.preventDefault();
            tabs[(next + tabs.length) % tabs.length].focus();
        });
        return tab;
    });
    list.setAttribute('role', 'tablist');
    list.replaceChildren(...tabs);
    select(tabs[active] ? active : 0);
}

export function mountReaderBlocks(fragment, blocks) {
    if (!blocks?.length) return;
    const slots = new Map(blocks.map(block => [block.slotId, block]));
    for (const root of fragment.querySelectorAll('[data-wp-mem-reader]')) {
        const block = slots.get(root.dataset.wpMemReader);
        if (!block) continue;
        switch (block.type) {
            case 'core/math': mountFormula(root, block.mathML); break;
            case 'core/social-link': mountSocialIcon(root, block.paths); break;
            case 'core/embed': mountPlayer(root, block.player); break;
            case 'core/tabs': mountTabs(root, block); break;
            case 'core/image': {
                const img = root.querySelector('img');
                if (!img || !/^[1-9]\d{0,3}(?:\/[1-9]\d{0,3})?$/.test(block.ratio)) break;
                img.style.aspectRatio = block.ratio;
                img.style.objectFit = block.scale === 'contain' ? 'contain' : 'cover';
                break;
            }
        }
    }
}
