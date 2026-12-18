import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['loading', 'error'];

    attach({ target, detail: { component } }) {
        if (target !== this.element) return;

        this.component = component;
        component.on('loading.state:started', this.onRequestStarted);
        component.on('response:error', this.onResponseError);
    }

    detach({ target }) {
        if (target !== this.element || !this.component) return;

        this.component.off('loading.state:started', this.onRequestStarted);
        this.component.off('response:error', this.onResponseError);
        this.component = null;
    }

    onRequestStarted = (element, request) => {
        this.errorTarget.hidden = true;
        const component = this.component;

        request.promise.catch(() => {
            if (this.component !== component || !element.isConnected) return;

            this.loadingTarget.hidden = true;
            element.removeAttribute('aria-busy');
            this.errorTarget.hidden = false;
        });
    };

    onResponseError = (response, controls) => {
        controls.displayError = false;
        this.errorTarget.hidden = false;
    };
}
