import { Controller } from '@hotwired/stimulus';

// Toggles the .dark class on <html>; the choice is remembered (the inline script in base.html.twig applies it before paint).
export default class extends Controller {
    toggle() {
        const dark = document.documentElement.classList.toggle('dark');
        try { localStorage.setItem('theme', dark ? 'dark' : 'light'); } catch (e) {}
    }
}
