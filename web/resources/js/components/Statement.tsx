import { useEffect, useRef } from 'react';
import { renderMath } from '@/lib/math';

/** A problem statement. `html` is sanitised on the server (allow-list, no attributes but class/href/align). */
export function Statement({ html, className = '' }: { html: string; className?: string }) {
    const ref = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (ref.current) void renderMath(ref.current);
    }, [html]);
    return <div ref={ref} className={`statement ${className}`} dangerouslySetInnerHTML={{ __html: html }} />;
}
