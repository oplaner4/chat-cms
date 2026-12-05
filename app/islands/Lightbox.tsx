import { useEffect, useState } from "react";
import YetAnotherLightbox from "yet-another-react-lightbox";
import type { SlideImage } from "yet-another-react-lightbox";
import "yet-another-react-lightbox/styles.css";
import type { IslandProps } from "./registry";

type Image = {
  url: string;
  alt: string;
  width: number | null;
  height: number | null;
  /** width in pixels => URL of the resized copy */
  variants: Record<string, string>;
};

function slide(image: Image): SlideImage {
  const { url, alt, width, height, variants } = image;
  const known = width !== null && height !== null && width > 0;
  return {
    src: url,
    alt,
    width: width ?? undefined,
    height: height ?? undefined,
    srcSet: known
      ? Object.entries(variants).map(([w, src]) => ({
          src,
          width: Number(w),
          height: Math.round((Number(w) * height) / width),
        }))
      : undefined,
  };
}

/**
 * Opens a gallery's images in a lightbox. The gallery's own <img> elements stay; they become buttons, and the
 * lightbox renders into a portal on <body>.
 */
export function Lightbox({ images, island }: IslandProps<{ images: Image[] }>) {
  const [index, setIndex] = useState(-1);

  useEffect(() => {
    const imgs = Array.from(island.querySelectorAll("img")).slice(0, images.length);
    const cleanups = imgs.map((img, i) => {
      const onClick = () => setIndex(i);
      const onKeyDown = (e: KeyboardEvent) => {
        if (e.key === "Enter" || e.key === " ") {
          e.preventDefault();
          setIndex(i);
        }
      };
      // What was there before (or its absence), put back on cleanup.
      const before = (["tabindex", "role", "aria-label"] as const).map(
        (name) => [name, img.getAttribute(name)] as const,
      );
      img.tabIndex = 0;
      img.setAttribute("role", "button");
      // The label becomes the accessible name, so it keeps the alt text.
      const label = `Open image ${i + 1} of ${images.length}`;
      img.setAttribute("aria-label", img.alt === "" ? label : `${label}: ${img.alt}`);
      img.addEventListener("click", onClick);
      img.addEventListener("keydown", onKeyDown);
      return () => {
        img.removeEventListener("click", onClick);
        img.removeEventListener("keydown", onKeyDown);
        for (const [name, value] of before) {
          if (value === null) img.removeAttribute(name);
          else img.setAttribute(name, value);
        }
      };
    });
    return () => cleanups.forEach((cleanup) => cleanup());
  }, [island, images.length]);

  return (
    <YetAnotherLightbox
      open={index >= 0}
      index={Math.max(index, 0)}
      close={() => setIndex(-1)}
      slides={images.map(slide)}
    />
  );
}
