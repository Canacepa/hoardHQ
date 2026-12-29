import { Controller } from '@hotwired/stimulus';

// Opens/closes a native <dialog> as a modal; clicking the backdrop closes it.
export default class extends Controller {
    static targets = ['dialog'];
    static values = { open: Boolean };

    connect() {
        if (this.openValue) {
            this.openValue = false; // once: not again when the page comes back from Turbo's cache
            this.dialogTarget.showModal();
        }
    }

    open() {
        this.dialogTarget.showModal();
    }

    close() {
        this.dialogTarget.close();
    }

    backdrop(e) {
        if (e.target === this.dialogTarget) this.close();
    }
}
