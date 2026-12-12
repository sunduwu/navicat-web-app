import type { SqlRange } from '@/types/query';

/**
 * The part of a script a statement's range covers. The server counts lines by "\n" only
 * (a "\r" belongs to its line) and columns in UTF-16 units, like JavaScript strings.
 */
export function textInRange(text: string, range: SqlRange): string {
    const lines = text.split('\n').slice(range.startLine - 1, range.endLine);
    const last = lines.length - 1;

    if (last < 0) {
        return '';
    }

    // The end is cut first: on a single line it counts from the start of the line.
    lines[last] = lines[last]!.slice(0, range.endColumn - 1);
    lines[0] = lines[0]!.slice(range.startColumn - 1);

    return lines.join('\n');
}
