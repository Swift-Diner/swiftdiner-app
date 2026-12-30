export function settingsScope(route, restaurantId) {
    if (route.meta.isTable && route.params.slug) {
        return `table:${route.params.slug}`;
    }

    if (restaurantId && route.meta.auth && route.meta.isFrontend === false && route.meta.layout !== "platform") {
        return `restaurant:${restaurantId}`;
    }

    return "platform";
}
