import { themeQuartz } from 'ag-grid-community';

/** AG Grid theme from the app's design tokens, so grids follow the light/dark theme. */
export const gridTheme = themeQuartz.withParams({
    backgroundColor: 'var(--c-surface)',
    foregroundColor: 'var(--c-fg)',
    headerBackgroundColor: 'var(--c-surface-2)',
    headerTextColor: 'var(--c-fg-muted)',
    borderColor: 'var(--c-border)',
    accentColor: 'var(--c-accent)',
    rowHoverColor: 'var(--c-hover)',
    selectedRowBackgroundColor: 'var(--c-selected)',
    oddRowBackgroundColor: 'var(--c-surface)',
    fontFamily: 'var(--font-mono)',
    headerFontFamily: 'var(--font-sans)',
    fontSize: 12,
    headerFontSize: 11.5,
    rowHeight: 24,
    headerHeight: 28,
    cellHorizontalPadding: 8,
    wrapperBorderRadius: 0,
    borderRadius: 2,
    wrapperBorder: false,
});
