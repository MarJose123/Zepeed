import { createInertiaApp, router } from "@inertiajs/vue3";
import { http } from "@inertiajs/vue3";
import { echo } from "@laravel/echo-vue";
import { configureEcho } from "@laravel/echo-vue";
import { resolvePageComponent } from "laravel-vite-plugin/inertia-helpers";
import type { DefineComponent } from "vue";
import { createApp, h } from "vue";
import { ZiggyVue } from "ziggy-js";
import "../css/app.css";
import { useNotification } from "@/composables/useNotification";
import { initializeTheme } from "./composables/useAppearance";

const { notify } = useNotification();

const isSecure = window.location.protocol === "https:";
const pusherPort = Number(
    import.meta.env.VITE_PUSHER_PORT ||
        window.location.port ||
        (isSecure ? 443 : 6001),
);
const pusherScheme =
    import.meta.env.VITE_PUSHER_SCHEME || (isSecure ? "https" : "http");

configureEcho({
    broadcaster: "pusher",
    key: window.ZEEPED_PUSHER_APP_KEY || import.meta.env.VITE_PUSHER_APP_KEY,
    cluster: import.meta.env.VITE_PUSHER_APP_CLUSTER ?? "mt1",
    wsHost: import.meta.env.VITE_PUSHER_HOST || window.location.hostname,
    wsPort: pusherPort,
    wssPort: pusherPort,
    forceTLS: pusherScheme === "https",
    disableStats: true,
    enabledTransports: window.location.protocol === "https:" ? ["wss"] : ["ws"],
});

// @see: https://laravel.com/docs/12.x/broadcasting#only-to-others-configuration
router.on("before", (event) => {
    const socketId: string | undefined = echo().socketId();

    if (socketId) {
        event.detail.visit.headers["X-Socket-ID"] = socketId;
    }
});

http.onError((error) => {
    if ([401, 419].includes(Number(error.code))) {
        notify({
            type: "error",
            title: "Session Expired!",
            message: "Your session has expired. Please login again.",
        });
        router.flushAll();
        router.visit(route("login"));
    }
});

const appName = import.meta.env.VITE_APP_NAME || "Zepeed";

await createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) =>
        resolvePageComponent(
            `./pages/${name}.vue`,
            import.meta.glob<DefineComponent>("./pages/**/*.vue"),
        ),
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: "#4B5563",
    },
});

// This will set light / dark mode on page load...
initializeTheme();
