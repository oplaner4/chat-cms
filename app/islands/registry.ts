import type { ComponentType } from "react";
import { Lightbox } from "./Lightbox";

/** Every island gets its JSON props plus `island`, the element it was placed on (its static markup stays). */
export type IslandProps<P> = P & { island: HTMLElement };

/** Island name (as in island('Name', …) in a template) => component. The only list of islands. */
export const registry: Record<string, ComponentType<IslandProps<any>>> = { Lightbox };
