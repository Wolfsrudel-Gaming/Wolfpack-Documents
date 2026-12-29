/* Wolfpack Documents – QR-Codes und Bildexport der Dokumente */
(function () {
    'use strict';

    // QR-Codes für die Echtheitsprüfung erzeugen
    document.querySelectorAll('[data-qr]').forEach(function (el) {
        if (typeof qrcode !== 'function') { return; }
        var qr = qrcode(0, 'M');
        qr.addData(el.dataset.qr);
        qr.make();
        el.innerHTML = qr.createSvgTag({ cellSize: 2, margin: 0, scalable: true });
    });

    // US-Dokumente: leicht zu lange Formulare auf ein Blatt US Letter verkleinern (bis 76 %), längere bleiben mehrseitig
    var MM = 96 / 25.4;
    function fitPage(paper, mm) {
        var page = mm * MM, cs = getComputedStyle(paper);
        if (paper.scrollHeight <= page + 2 || paper.querySelector('.us-fit')) { return; }
        var padX = parseFloat(cs.paddingLeft) + parseFloat(cs.paddingRight), top = parseFloat(cs.paddingTop), w = paper.clientWidth - padX;
        page -= Math.min(parseFloat(cs.paddingBottom), 3 * MM);
        var box = document.createElement('div');
        box.className = 'us-fit';
        Array.prototype.slice.call(paper.children).forEach(function (c) { if (!/watermark|us-lines/.test(c.className) && c.tagName !== 'STYLE') { box.appendChild(c); } });
        paper.appendChild(box);
        for (var z = 0.97; z >= 0.76; z -= 0.03) {
            box.style.width = (w / z) + 'px';
            box.style.minHeight = '0';
            if (box.scrollHeight * z + top <= page) {
                box.style.minHeight = ((page - top) / z) + 'px';
                box.style.transform = 'scale(' + z + ')';
                // Platz der unverkleinerten Fassung zurücknehmen, sonst druckt der Browser eine leere zweite Seite
                box.style.marginBottom = (-box.offsetHeight * (1 - z)) + 'px';
                box.style.marginRight = (-w / z * (1 - z)) + 'px';
                paper.style.height = mm + 'mm';
                return;
            }
        }
        while (box.firstChild) { paper.appendChild(box.firstChild); }
        box.remove();
        paper.classList.add('us-long');
    }

    // Schriftsatzpapier: Textzeilen und Zeilennummern auf ein gemeinsames Raster legen
    function pleadingLines(paper) {
        var body = paper.querySelector('.us-body'), nums = paper.querySelector('.us-lines'), foot = paper.querySelector('.us-foot');
        if (!body || !nums || !foot) { return; }
        [8.4, 7.2, 6.2].some(function (mm) {
            var L = mm * MM;
            paper.style.setProperty('--pl', L + 'px');
            paper.classList.add('us-ruled');
            Array.prototype.forEach.call(body.children, function (c) {
                c.style.marginTop = '';
                var rest = (c.offsetTop - body.offsetTop) % L;
                if (rest > 0.6 && L - rest > 0.6) { c.style.marginTop = (parseFloat(getComputedStyle(c).marginTop) + L - rest) + 'px'; }
            });
            return paper.scrollHeight <= 279.4 * MM + 2;
        });
        var L = parseFloat(paper.style.getPropertyValue('--pl')), n = Math.floor((foot.offsetTop - body.offsetTop) / L);
        nums.innerHTML = '';
        for (var i = 1; i <= n; i++) { var s = document.createElement('span'); s.textContent = i; nums.appendChild(s); }
        nums.style.top = body.offsetTop + 'px';
        nums.style.bottom = 'auto';
    }
    function layoutPapers() {
        document.querySelectorAll('.paper.us-pleading-paper').forEach(pleadingLines);
        document.querySelectorAll('.paper.us:not(.us-pleading-paper):not(.idcard), .paper.us-rx').forEach(function (p) {
            fitPage(p, p.classList.contains('a6l') ? 105 : (p.classList.contains('a5') ? 210 : 279.4));
        });
    }
    if (document.fonts && document.fonts.ready) { document.fonts.ready.then(layoutPapers); } else { layoutPapers(); }

    // Der Bildexport kennt weder object-fit noch filter: zugeschnittene und eingefärbte Bilder (Lichtbilder, Wappen) vorher fertig zeichnen
    function bakeImages(doc) {
        return Promise.all(Array.from(doc.querySelectorAll('.paper img')).map(function (img) {
            var cs = doc.defaultView.getComputedStyle(img), w = img.offsetWidth, h = img.offsetHeight, nw = img.naturalWidth, nh = img.naturalHeight;
            if (!w || !h || !nw || !nh || (cs.filter === 'none' && !/cover|contain/.test(cs.objectFit))) { return null; }
            var cv = document.createElement('canvas'), k = 3, ctx = cv.getContext('2d');
            cv.width = Math.round(w * k); cv.height = Math.round(h * k);
            var r = cs.objectFit === 'cover' ? Math.max(cv.width / nw, cv.height / nh) : Math.min(cv.width / nw, cv.height / nh);
            var dw = /cover|contain/.test(cs.objectFit) ? nw * r : cv.width, dh = /cover|contain/.test(cs.objectFit) ? nh * r : cv.height;
            var pos = cs.objectPosition.split(' ').map(parseFloat);
            if (cs.filter !== 'none') { ctx.filter = cs.filter; }
            try {
                ctx.drawImage(img, (cv.width - dw) * (isNaN(pos[0]) ? 50 : pos[0]) / 100, (cv.height - dh) * (isNaN(pos[1]) ? 50 : pos[1]) / 100, dw, dh);
                img.src = cv.toDataURL('image/png');
            } catch (e) { return null; } // fremde Bildquelle: unverändert lassen
            img.style.objectFit = 'fill';
            img.style.filter = 'none';
            return img.decode ? img.decode().catch(function () {}) : null;
        }));
    }

    // Kartenschriften: Beim Bildexport wird jedes SVG einzeln gezeichnet und sieht die Schriften der Seite nicht, daher eingebettet mitgeben
    var cardFonts = null;
    function loadCardFonts() {
        var rules = [];
        Array.from(document.styleSheets).forEach(function (sheet) {
            try { Array.from(sheet.cssRules).forEach(function (r) { if (r.type === 5 && /WP /.test(r.style.getPropertyValue('font-family'))) { rules.push([r, sheet.href]); } }); } catch (e) { /* fremdes Stylesheet */ }
        });
        return Promise.all(rules.map(function (x) {
            var src = x[0].style.getPropertyValue('src'), m = src.match(/url\(["']?([^"')]+)/);
            return m && fetch(new URL(m[1], x[1] || location.href)).then(function (r) { return r.blob(); }).then(function (b) {
                return new Promise(function (ok) { var f = new FileReader(); f.onload = function () { ok({ family: x[0].style.getPropertyValue('font-family').replace(/["']/g, ''), css: x[0].cssText.replace(m[1], f.result) }); }; f.readAsDataURL(b); });
            }).catch(function () { return null; });
        })).then(function (l) { return l.filter(Boolean); });
    }
    function prepareExport(doc) {
        var arts = Array.from(doc.querySelectorAll('.paper .idc-art'));
        if (!arts.length) { return bakeImages(doc); }
        cardFonts = cardFonts || loadCardFonts();
        return Promise.all([bakeImages(doc), cardFonts.then(function (fonts) {
            arts.forEach(function (svg) {
                var html = svg.innerHTML, st = doc.createElementNS('http://www.w3.org/2000/svg', 'style');
                st.textContent = fonts.filter(function (f) { return html.indexOf(f.family) >= 0; }).map(function (f) { return f.css; }).join('\n');
                if (st.textContent) { svg.insertBefore(st, svg.firstChild); }
            });
        })]);
    }

    // Dokument als PNG speichern (z.B. zum Teilen im Discord / In-Game-Handy)
    document.querySelectorAll('[data-export-png]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (typeof html2canvas !== 'function') { alert('Bildexport nicht verfügbar.'); return; }
            var papers = document.querySelectorAll('#doc-stage .paper');
            var label = btn.textContent;
            btn.disabled = true;
            btn.textContent = 'Wird erstellt …';
            var jobs = Array.prototype.map.call(papers, function (paper) {
                return html2canvas(paper, {
                    scale: paper.classList.contains('idcard') ? 4 : 2, backgroundColor: null, useCORS: true, logging: false,
                    onclone: prepareExport
                });
            });
            Promise.all(jobs).then(function (canvases) {
                // Mehrere Seiten untereinander zu einem Bild zusammenfügen
                var gap = 40;
                var width = Math.max.apply(null, canvases.map(function (c) { return c.width; }));
                var height = canvases.reduce(function (s, c) { return s + c.height; }, 0) + gap * (canvases.length - 1);
                var out = document.createElement('canvas');
                out.width = width; out.height = height;
                var ctx = out.getContext('2d');
                var y = 0;
                canvases.forEach(function (c) { ctx.drawImage(c, (width - c.width) / 2, y); y += c.height + gap; });
                var a = document.createElement('a');
                a.download = btn.dataset.exportPng + '.png';
                a.href = out.toDataURL('image/png');
                document.body.appendChild(a); a.click(); a.remove();
            }).catch(function (e) {
                alert('Bildexport fehlgeschlagen: ' + e);
            }).finally(function () {
                btn.disabled = false; btn.textContent = label;
            });
        });
    });
})();
