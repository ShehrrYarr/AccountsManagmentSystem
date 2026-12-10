{{--
    Opening another page without reloading the whole site (Livewire "navigate").

    A click on a link to one of this site's pages is fetched in the background and only the page
    body is swapped, so the CSS, the JavaScript libraries and the header/sidebar scripts stay loaded.
    Links that must open the normal way: other sites, new tabs, downloads (CSV / PDF / print /
    files), the sign-in pages, and anything marked data-no-navigate (on the link or a parent).

    The Herozi template sets the page up once, on page load. After each swap this puts back what
    it did: the layout / theme attributes on <html>, the sidebar menu (scroll bar, open group,
    active item, kept scroll position), the header buttons, the scroll-to-top button and the
    page loader. The library scripts carry data-navigate-once so they are not run again.
--}}
<script data-navigate-once>
    (() => {
        const BASE = @js(rtrim(parse_url(url('/'), PHP_URL_PATH) ?? '', '/'));
        // Paths (after BASE) that are files, exports or other layouts: always a normal page load.
        const NATIVE = [
            /^\/files\//,
            /^\/statements\/[^/]+\/[^/]+\/(csv|pdf|print)$/,
            /^\/reports\/[^/]+\/(csv|pdf|print)$/,
            /^\/department\/ledger\/(csv|pdf|print)$/,
            /^\/(login|logout|forgot-password|reset-password|register|herozi|livewire|api|storage)(\/|$)/,
        ];

        function shouldNavigate(a, e) {
            if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return false;
            if (a.closest('[data-no-navigate]') || a.hasAttribute('download') || a.hasAttribute('wire:navigate')) return false;
            if (a.target && a.target !== '_self') return false;
            if (a.matches('[data-bs-toggle], [wire\\:click], [x-on\\:click], [\\@click]')) return false;
            const href = a.getAttribute('href') || '';
            if (! href || href.startsWith('#') || /^(javascript|mailto|tel):/i.test(href)) return false;
            const url = new URL(a.href, location.href);
            if (url.origin !== location.origin) return false;
            if (url.pathname !== BASE && ! url.pathname.startsWith(BASE + '/')) return false;
            const path = url.pathname.slice(BASE.length) || '/';
            if (NATIVE.some((re) => re.test(path))) return false;
            // Only a #fragment on this same page: let the browser scroll.
            if (url.hash && url.pathname === location.pathname && url.search === location.search) return false;
            return true;
        }

        // Capture phase: the sidebar's own click handlers stop clicks from bubbling.
        window.addEventListener('click', (e) => {
            const a = e.target instanceof Element ? e.target.closest('a[href]') : null;
            if (! a || e.defaultPrevented || ! window.Livewire?.navigate || ! shouldNavigate(a, e)) return;
            e.preventDefault();
            const phoneMenu = a.closest('#smallScreenSidebar');
            if (phoneMenu) {
                window.bootstrap?.Offcanvas.getOrCreateInstance(phoneMenu).hide();
            } else {
                window.amsBusy?.start(a, 15000); // spinner on the link until the page appears
            }
            Livewire.navigate(a.href);
        }, true);

        // ── Before / at the swap ──────────────────────────────────────────────────────────

        let htmlAttrs = [];
        let sidebarScroll = 0;
        let swapped = false;
        const sidebarScroller = () => {
            const menu = document.getElementById('sidebarMenu');
            return menu ? (window.SimpleBar?.instances?.get(menu)?.getScrollElement() ?? menu) : null;
        };

        document.addEventListener('livewire:navigating', (e) => {
            // Livewire copies the new page's <html> attributes, which drops the layout and theme
            // the template set (data-main-layout, data-bs-theme, …): keep the current ones.
            htmlAttrs = [...document.documentElement.attributes].map((a) => [a.name, a.value]);
            sidebarScroll = sidebarScroller()?.scrollTop ?? 0;
            e.detail?.onSwap?.(() => {
                swapped = true;
                // Another layout (sign-in page, error page): load it the normal way.
                if (! document.body.hasAttribute('data-ams-app')) {
                    location.reload();
                    return;
                }
                htmlAttrs.forEach(([name, value]) => document.documentElement.setAttribute(name, value));
                document.getElementById('preloader')?.classList.add('hidden');
            });
        });

        // ── After the swap: set the new page up as the template does on load ─────────────────

        const layout = () => document.documentElement.getAttribute('data-main-layout');

        function sidebarScrollBar(restoreTo) {
            const menu = document.getElementById('sidebarMenu');
            if (! menu) return;
            if ((layout() === 'vertical' || layout() === 'two-column') && window.SimpleBar) {
                menu.classList.add('simplebar');
                new SimpleBar(menu);
            }
            if (typeof dropdownInit === 'function') dropdownInit();
            const scroller = sidebarScroller();
            if (scroller && restoreTo) scroller.scrollTop = restoreTo;
        }

        // The template's own sidebar.js / layout.js functions where they are global, the same steps otherwise.
        function setLayout(value) {
            sessionStorage.setItem('data-main-layout', value);
            document.documentElement.setAttribute('data-main-layout', value);
            const menu = document.getElementById('sidebarMenu');
            const all = document.getElementById('all-menu-items');
            if (! menu || ! all) return;
            if (value === 'vertical' || value === 'two-column') {
                setTimeout(() => {
                    menu.innerHTML = all.parentElement.innerHTML;
                    sidebarScrollBar();
                    if (typeof findActiveMenu === 'function') findActiveMenu(value);
                }, 100);
            } else {
                setTimeout(() => {
                    const bar = window.SimpleBar?.instances?.get(menu);
                    if (! bar) return;
                    bar.unMount();
                    menu.innerHTML = document.getElementById('all-menu-items').parentElement.innerHTML;
                    if (typeof dropdownInit === 'function') dropdownInit();
                }, 500);
            }
        }

        function applyTheme(theme) {
            const shown = theme === 'auto' ? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') : theme;
            document.documentElement.setAttribute('data-bs-theme', shown);
            sessionStorage.setItem('data-bs-theme', theme);
        }

        function headerButtons() {
            document.querySelector('.sidebar-toggle')?.addEventListener('click', () => {
                setLayout(layout() === 'small-icon' ? 'vertical' : 'small-icon');
            });
            document.querySelector('.small-screen-horizontal-toggle')?.addEventListener('click', () => {
                document.querySelector('.app-sidebar')?.classList.toggle('show');
                document.querySelector('.horizontal-overlay')?.classList.toggle('show');
            });
            document.querySelector('.horizontal-overlay')?.addEventListener('click', () => {
                document.querySelector('.small-screen-horizontal-toggle')?.click();
            });
            [['light-theme', 'light'], ['dark-theme', 'dark'], ['system-theme', 'auto']].forEach(([id, theme]) => {
                document.getElementById(id)?.addEventListener('click', () => applyTheme(theme));
            });
            document.querySelectorAll('.custom-toggle').forEach((button) => button.addEventListener('click', () => {
                button.classList.toggle('active');
                button.setAttribute('aria-pressed', button.getAttribute('aria-pressed') !== 'true');
            }));
            document.getElementById('fullscreen-button')?.addEventListener('click', () => {
                document.fullscreenElement ? document.exitFullscreen?.() : document.documentElement.requestFullscreen?.();
            });
            document.getElementById('progress-scroll')?.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
        }

        // Scroll-to-top ring: follows whichever page is showing (the template's listener keeps the first page's).
        function scrollRing() {
            const wrap = document.querySelector('.progress-wrap');
            const ring = wrap?.querySelector('.progress');
            if (! ring) return;
            const length = 282.6;
            const height = document.documentElement.scrollHeight - innerHeight;
            ring.style.strokeDasharray = `${length} ${length}`;
            ring.style.strokeDashoffset = `${height > 0 ? length - (scrollY * length / height) : length}`;
            wrap.classList.toggle('active-progress', scrollY > 200);
        }

        document.addEventListener('livewire:navigated', () => {
            if (! swapped) return; // the first page load: the template has done it all
            swapped = false;
            if (typeof findActiveMenu === 'function') {
                try { findActiveMenu(); } catch (e) {}
            }
            sidebarScrollBar(sidebarScroll);
            headerButtons();
            scrollRing();
            window.amsLinkLabels?.();
            window.addEventListener('scroll', scrollRing, { passive: true });
        });
    })();
</script>
