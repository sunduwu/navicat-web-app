import { mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { beforeEach, describe, expect, it, vi } from "vitest";
import StatusBar from "@/components/layout/StatusBar.vue";
import { useConnectionsStore } from "@/stores/connections";
import { useWorkspaceStore } from "@/stores/workspace";
import type { ConnectionProfile } from "@/types";

vi.mock("@inertiajs/vue3", () => ({
    usePage: () => ({
        props: {
            app: { environment: "production", version: "1" },
            auth: { user: { roleLabel: "Developer" }, permissions: [] },
        },
    }),
}));

function profile(id: number, type: string): ConnectionProfile {
    return {
        id,
        name: `c${id}`,
        type,
        state: { status: "connected" },
    } as unknown as ConnectionProfile;
}

describe("StatusBar", () => {
    beforeEach(() => {
        setActivePinia(createPinia());
        useConnectionsStore().items = [
            profile(1, "oracle"),
            profile(2, "pgsql"),
        ];
    });

    it("reminds that changes need COMMIT on an Oracle query tab only", async () => {
        const workspace = useWorkspaceStore();
        const wrapper = mount(StatusBar);

        workspace.open("query", { key: "a", params: { connectionId: 1 } });
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-testid="status-commit-model"]').text()).toBe(
            "Oracle: changes need COMMIT",
        );

        workspace.open("query", { key: "b", params: { connectionId: 2 } });
        await wrapper.vm.$nextTick();
        expect(
            wrapper.find('[data-testid="status-commit-model"]').exists(),
        ).toBe(false);
    });
});
