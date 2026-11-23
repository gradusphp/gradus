// @ts-check
import { defineConfig } from 'astro/config';
import starlight from '@astrojs/starlight';

// The landing pages (/ and /it/) are plain Astro pages; the documentation lives under /docs/ and /it/docs/.
// Reference pages (commands, versions, rules) are generated from the CLI and data/*.json: npm run generate.
export default defineConfig({
  site: 'https://lockstep.tech',
  integrations: [
    starlight({
      title: 'Lockstep',
      description: 'Upgrade Laravel and PHP together, one verified step at a time, on your machine.',
      defaultLocale: 'root',
      locales: {
        root: { label: 'English', lang: 'en' },
        it: { label: 'Italiano', lang: 'it' },
      },
      logo: { src: './src/assets/mark.svg', alt: 'Lockstep' },
      favicon: '/favicon.svg',
      components: {
        ThemeProvider: './src/components/ThemeProvider.astro',
        ThemeSelect: './src/components/DocsThemeSelect.astro',
        LanguageSelect: './src/components/DocsLanguageSelect.astro',
      },
      customCss: ['@fontsource/overpass/400.css', '@fontsource/overpass/600.css', '@fontsource/overpass/800.css', '@fontsource/overpass-mono/400.css', './src/styles/docs.css'],
      social: [{ icon: 'github', label: 'GitHub', href: 'https://github.com/lockstep-php/lockstep' }],
      sidebar: [
        { label: 'Start here', translations: { it: 'Per iniziare' }, items: [{ autogenerate: { directory: 'docs/start' } }] },
        { label: 'Guides', translations: { it: 'Guide' }, items: [{ autogenerate: { directory: 'docs/guides' } }] },
        { label: 'Reference', translations: { it: 'Riferimento' }, items: [{ autogenerate: { directory: 'docs/reference' } }] },
      ],
    }),
  ],
});
