let initialization: Promise<Window['Echo'] | undefined> | undefined;

/** Load realtime dependencies only on screens that actually subscribe to events. */
export function ensureEcho(): Promise<Window['Echo'] | undefined> {
    if (typeof window === 'undefined') return Promise.resolve(undefined);
    if (window.Echo) return Promise.resolve(window.Echo);

    const pusherKey = import.meta.env.VITE_PUSHER_APP_KEY;
    const reverbKey = import.meta.env.VITE_REVERB_APP_KEY;
    if (!pusherKey && !reverbKey) return Promise.resolve(undefined);

    if (!initialization) {
        initialization = Promise.all([import('laravel-echo'), import('pusher-js')])
            .then(([echoModule, pusherModule]) => {
                const Echo = echoModule.default;
                const Pusher = pusherModule.default;
                window.Pusher = Pusher;

                if (pusherKey) {
                    window.Echo = new Echo({
                        broadcaster: 'pusher',
                        key: pusherKey,
                        cluster: import.meta.env.VITE_PUSHER_APP_CLUSTER ?? 'mt1',
                        wsHost: import.meta.env.VITE_PUSHER_HOST || `ws-${import.meta.env.VITE_PUSHER_APP_CLUSTER}.pusher.com`,
                        wsPort: import.meta.env.VITE_PUSHER_PORT ?? 80,
                        wssPort: import.meta.env.VITE_PUSHER_PORT ?? 443,
                        forceTLS: (import.meta.env.VITE_PUSHER_SCHEME ?? 'https') === 'https',
                        enabledTransports: ['ws', 'wss'],
                        authEndpoint: '/broadcasting/auth',
                    });
                } else {
                    window.Echo = new Echo({
                        broadcaster: 'reverb',
                        key: reverbKey,
                        wsHost: import.meta.env.VITE_REVERB_HOST || window.location.hostname,
                        wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
                        wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
                        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
                        enabledTransports: ['ws', 'wss'],
                        authEndpoint: '/broadcasting/auth',
                    });
                }

                return window.Echo;
            })
            .catch((error) => {
                initialization = undefined;
                console.error('Unable to initialize realtime connection', error);
                return undefined;
            });
    }

    return initialization;
}
