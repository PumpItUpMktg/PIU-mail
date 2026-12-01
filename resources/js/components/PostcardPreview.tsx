import { useEffect, useRef, useState } from 'react';

/** Shows Lob-ready postcard HTML at true proportions, scaled to the box width. */
export default function PostcardPreview({ html, inches, label }: { html: string; inches: [number, number]; label: string }) {
    const box = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(400);
    const [w, h] = [inches[0] * 96, inches[1] * 96]; // CSS px per inch

    useEffect(() => {
        const el = box.current;
        if (!el) return;
        const ro = new ResizeObserver(() => setWidth(el.clientWidth));
        ro.observe(el);
        return () => ro.disconnect();
    }, []);
    const scale = width / w;

    return (
        <figure className="space-y-1">
            <div ref={box} className="relative overflow-hidden rounded border border-slate-300 bg-white shadow-sm" style={{ height: h * scale }}>
                <iframe
                    title={label}
                    srcDoc={html}
                    sandbox=""
                    style={{ width: w, height: h, transform: `scale(${scale})`, transformOrigin: 'top left', border: 0, position: 'absolute', left: 0, top: 0 }}
                />
            </div>
            <figcaption className="text-xs text-slate-500">{label}</figcaption>
        </figure>
    );
}
