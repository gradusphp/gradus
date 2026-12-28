// @ts-check
import { defineConfig } from 'astro/config';
import starlight from '@astrojs/starlight';

// The landing pages (/ and /it/) are plain Astro pages; the documentation lives under /docs/ and /it/docs/.
// Reference pages (commands, versions, rules) are generated from the CLI and data/*.json: npm run generate.
export default defineConfig({
  site: 'https://getgradus.dev',
  integrations: [
    starlight({
      title: 'Gradus PHP',
      description: 'Upgrade Laravel and PHP together, one verified step at a time, on your machine.',
      defaultLocale: 'root',
      locales: {
        root: { label: 'English', lang: 'en' },
        it: { label: 'Italiano', lang: 'it' },
      },
      logo: { light: './src/assets/mark-light.svg', dark: './src/assets/mark-dark.svg', alt: 'Gradus' },
      favicon: '/favicon.svg',
      // The image shown when a page is shared (scripts/share-image.html).
      head: [
        { tag: 'meta', attrs: { property: 'og:image', content: 'https://getgradus.dev/share.png' } },
        { tag: 'meta', attrs: { property: 'og:image:width', content: '1200' } },
        { tag: 'meta', attrs: { property: 'og:image:height', content: '630' } },
        { tag: 'meta', attrs: { property: 'og:image:alt', content: 'Gradus PHP' } },
      ],
      components: {
        ThemeProvider: './src/components/ThemeProvider.astro',
        ThemeSelect: './src/components/DocsThemeSelect.astro',
        LanguageSelect: './src/components/DocsLanguageSelect.astro',
      },
      customCss: ['@fontsource/overpass/400.css', '@fontsource/overpass/600.css', '@fontsource/overpass/800.css', '@fontsource/overpass-mono/400.css', './src/styles/docs.css'],
      social: [{ icon: 'github', label: 'GitHub', href: 'https://github.com/gradusphp/gradus' }],
      sidebar: [
        { label: 'Start here', translations: { it: 'Per iniziare' }, items: [{ autogenerate: { directory: 'docs/start' } }] },
        { label: 'Guides', translations: { it: 'Guide' }, items: [{ autogenerate: { directory: 'docs/guides' } }] },
        { label: 'Reference', translations: { it: 'Riferimento' }, items: [{ autogenerate: { directory: 'docs/reference' } }] },
      ],
    }),
  ],
});
