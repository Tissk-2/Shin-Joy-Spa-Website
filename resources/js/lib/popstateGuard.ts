type PopstateInterceptor = (event: PopStateEvent) => boolean;

const interceptors = new Set<PopstateInterceptor>();
let installed = false;

// Must be installed before createInertiaApp so our window listener runs
// ahead of Inertia's AT_TARGET popstate handler (DOM dispatches AT_TARGET
// listeners strictly in registration order).
export function installPopstateGuard(): void {
  if (installed || typeof window === "undefined") return;
  installed = true;
  window.addEventListener("popstate", (event) => {
    for (const interceptor of interceptors) {
      if (interceptor(event) === true) {
        event.stopImmediatePropagation();
        return;
      }
    }
  });
}

export function registerPopstateInterceptor(
  interceptor: PopstateInterceptor,
): () => void {
  installPopstateGuard();
  interceptors.add(interceptor);
  return () => {
    interceptors.delete(interceptor);
  };
}
