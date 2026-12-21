import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ChangePasswordRequired from '@/components/dialogs/ChangePasswordRequired.vue';

const form = vi.hoisted(() => ({
    current_password: '',
    password: '',
    password_confirmation: '',
    errors: {} as Record<string, string>,
    processing: false,
    put: vi.fn(),
    reset: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({ useForm: () => form, router: { post: vi.fn() } }));

describe('ChangePasswordRequired', () => {
    it('blocks the workspace until the password is changed', async () => {
        const wrapper = mount(ChangePasswordRequired, { props: { reset: false } });

        expect(wrapper.find('[role="dialog"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Choose your own password');
        expect(wrapper.text()).not.toContain('An administrator reset your password.');

        await wrapper.find('form').trigger('submit');
        expect(form.put).toHaveBeenCalledWith('/settings/password', expect.any(Object));
    });

    it('says when the password was reset by an administrator', () => {
        const wrapper = mount(ChangePasswordRequired, { props: { reset: true } });

        expect(wrapper.text()).toContain('An administrator reset your password.');
    });
});
