// The site's languages: the landing and the docs build their language menus from this list (keep it in step with
// the locales in astro.config.mjs). `prefix` is the URL prefix; English is the root.
export const locales = [
  { code: 'en', prefix: '', label: 'English' },
  { code: 'it', prefix: '/it', label: 'Italiano' },
] as const;

export type LocaleCode = (typeof locales)[number]['code'];

/** The same page in another language: /it/docs/x/ ↔ /docs/x/. */
export function localizedPath(pathname: string, code: string): string {
  let rest = pathname;
  for (const l of locales) {
    if (l.prefix && (rest === l.prefix || rest.startsWith(`${l.prefix}/`))) {
      rest = rest.slice(l.prefix.length) || '/';
      break;
    }
  }
  const target = locales.find((l) => l.code === code);
  return `${target?.prefix ?? ''}${rest}`;
}
