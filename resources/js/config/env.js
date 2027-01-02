const ENV = {
    // The server that sent this page also answers it. An address fixed at build time would follow the build to every site.
    API_URL: window.location.origin,
    API_KEY: import.meta.env.VITE_API_KEY,
    GOOGLE_MAP_KEY: import.meta.env.VITE_GOOGLE_MAP_KEY,
    DEMO: import.meta.env.VITE_DEMO
};
export default ENV;
