import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

export default class extends Controller {
    async submit(event) {
        event.preventDefault();
        const form = event.target;
        // Send credentials only as POST action arguments, never as Live models.
        const fields = Object.fromEntries(new FormData(form));
        if (form.elements.password) form.elements.password.value = '';
        const component = await getComponent(this.element);
        await component.action('save', { fields });
    }
}
