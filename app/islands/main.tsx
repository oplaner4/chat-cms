import { createRoot } from "react-dom/client";
import { registry } from "./registry";

/** Mounts one island; a problem is logged and leaves the island's static markup as it is. */
function mount(el: HTMLElement): void {
  const name = el.dataset.island ?? "";
  if (!Object.hasOwn(registry, name)) {
    console.warn(`islands: unknown island "${name}"`, el);
    return;
  }
  const id = el.dataset.islandId ?? "";
  const data = id === "" ? null : document.getElementById(id);
  if (data === null) {
    console.warn(`islands: the data element #${id} of island "${name}" is missing`, el);
    return;
  }
  let props: unknown;
  try {
    props = JSON.parse(data.textContent ?? "");
  } catch (e) {
    console.warn(`islands: the props of island "${name}" are not valid JSON`, e);
    return;
  }
  if (typeof props !== "object" || props === null || Array.isArray(props)) {
    console.warn(`islands: the props of island "${name}" are not an object`, el);
    return;
  }
  const Component = registry[name];
  const root = document.createElement("div");
  el.append(root);
  createRoot(root).render(<Component {...props} island={el} />);
}

for (const el of document.querySelectorAll<HTMLElement>("[data-island]")) {
  mount(el);
}
