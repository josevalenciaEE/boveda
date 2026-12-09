/* Aplica tema y tamaño de letra antes de pintar la página (evita parpadeo).
   Archivo estático propio: compatible con la CSP (sin scripts en línea). */
(function () {
    try {
        var d = document.documentElement;
        var t = localStorage.getItem('bv.tema');
        var f = localStorage.getItem('bv.letra');
        if (t === 'light' || t === 'dark') d.setAttribute('data-theme', t);
        if (f && /^[0-3]$/.test(f)) d.setAttribute('data-font', f);
        if (localStorage.getItem('bv.menu') === 'colapsado') d.setAttribute('data-sidebar', 'collapsed');
    } catch (e) { /* sin almacenamiento: se usan los valores del sistema */ }
})();
