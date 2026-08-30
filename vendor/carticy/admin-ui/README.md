# Carticy Admin UI (`carticy/admin-ui`)

The unified Carticy admin design system: mount-scoped `--cv-*` design tokens,
`.cv-*` component CSS, React 18 primitives (JSX source, compiled by the
consuming plugin), and a server-validated onboarding framework. Adapted from
the SiteVitals v2 redesign language — calm, dense, near-black with a sparing
violet accent.

License: GPL-2.0-or-later — compiled output may ship inside WordPress.org
plugin artifacts.

**This package is the standard admin foundation for every current and future
Carticy plugin.** Do not create per-plugin design systems, and do not
resurrect the retired `design-system` / `admin-layout` / `admin-components`
packages — extend this one instead. Nothing here is product-specific: product
mappings, copy, and PHP page shells live in each plugin.

> This README is **stateless** — it describes the package and how to consume
> it on *any* Carticy plugin. Wherever you see `myplugin`, substitute your
> plugin's slug. Nothing here assumes a particular product.

---

## What's inside

```
css/tokens.css        Design tokens (--cv-*), scoped to .cv-root
css/components.css    All .cv-* components, global resets scoped to .cv-root
css/chrome.css        wp-admin "takeover" layer, gated by the body.cv-takeover class
css/admin-ui.css      @import entry point (tokens + components) for bundlers
js/src/index.js       React exports (JSX source, compiled by the consumer)
js/src/mount.js       adminUiRoot() mount-scoping helper
js/src/components/    Button, Spinner, Card, StatCard, StatusPill, Chip, Banner,
                      Tabs, SectionHeader, TextField/TextareaField/SelectField,
                      Toggle/ToggleRow, Modal, EmptyState, Table, SearchBar,
                      BulkActionBar
js/src/onboarding/    Stepper + useServerOnboarding (server-validated state
                      machine client)
```

The CSS in `css/` is prebuilt and ready to enqueue. The JS in `js/src/` is
**uncompiled JSX** — it compiles inside your plugin's webpack/babel build (see
Build setup). React is never bundled here; it resolves to the WordPress
`wp.element` global at runtime.

---

## Quick start (copy-paste)

Four pieces, all required. Skipping any one is the usual cause of "nothing
renders" or "invalid hook call".

### 1. composer.json

```json
{
    "repositories": [ { "type": "vcs", "url": "https://github.com/carticy-dev/admin-ui" } ],
    "require": { "carticy/admin-ui": "dev-master" }
}
```

Then `composer require carticy/admin-ui:dev-master`. Pull updates with
`composer update carticy/admin-ui`. (Use the GitHub repo — never a local
`path` repository — so CI and other machines can install it.)

### 2. Build setup (webpack + babel) — the part that bites people

The JSX compiles in *your* build, and React/i18n/api-fetch must resolve to the
WordPress script globals via **externals** (otherwise webpack bundles a second
React and every hook throws). preset-react must use the **classic runtime with
the `wp.element.createElement` pragma** (the automatic runtime would `import
'react'`, which isn't installed).

```js
// webpack.config.js
const path = require( 'path' );

module.exports = {
    // entry / output as usual, e.g. entry: { admin: './assets/js/src/admin/index.jsx' }

    externals: {
        '@wordpress/element': 'wp.element',
        '@wordpress/api-fetch': 'wp.apiFetch',
        '@wordpress/i18n': 'wp.i18n',
    },

    resolve: {
        extensions: [ '.js', '.jsx' ],
        alias: {
            '@carticy/admin-ui': path.resolve( __dirname, 'vendor/carticy/admin-ui/js/src' ),
        },
    },

    module: {
        rules: [ {
            test: /\.jsx?$/,
            exclude: /node_modules/,
            use: { loader: 'babel-loader', options: { presets: [
                [ '@babel/preset-env', { targets: 'defaults' } ],
                [ '@babel/preset-react', {
                    runtime: 'classic',
                    pragma: 'wp.element.createElement',
                    pragmaFrag: 'wp.element.Fragment',
                } ],
            ] } },
        } ],
    },
};
```

devDependencies: `@babel/core`, `@babel/preset-env`, `@babel/preset-react`,
`babel-loader`, `webpack`, `webpack-cli`. Import in your app:

```js
import { adminUiRoot, Button, Banner, Table, useServerOnboarding } from '@carticy/admin-ui';
```

### 3. Enqueue (PHP)

Register the script with the WordPress globals as **dependencies** (so they
exist before your bundle runs), and enqueue the three CSS files in order under
**plugin-unique handles** with your plugin's version:

```php
// React bundle — wp-element/api-fetch/i18n are the script deps for the externals.
wp_register_script(
    'myplugin-admin',
    plugins_url( 'assets/js/dist/admin.js', __FILE__ ),
    array( 'wp-element', 'wp-api-fetch', 'wp-i18n' ),
    MYPLUGIN_VERSION,
    true
);

// Design-system CSS, in order: tokens -> components -> chrome. Plugin-unique
// handles + your own version so multiple Carticy plugins/versions coexist.
$ui = plugins_url( 'vendor/carticy/admin-ui/css/', __FILE__ );
wp_enqueue_style( 'myplugin-admin-ui-tokens', $ui . 'tokens.css', array(), MYPLUGIN_VERSION );
wp_enqueue_style( 'myplugin-admin-ui', $ui . 'components.css', array( 'myplugin-admin-ui-tokens' ), MYPLUGIN_VERSION );
wp_enqueue_style( 'myplugin-admin-ui-chrome', $ui . 'chrome.css', array( 'myplugin-admin-ui' ), MYPLUGIN_VERSION );
wp_enqueue_script( 'myplugin-admin' );

// Pass server data to the app (REST namespace, nonce is handled by api-fetch).
wp_add_inline_script( 'myplugin-admin',
    'window.mypluginAdmin = ' . wp_json_encode( array(
        'restNamespace' => 'myplugin/v1',
        'mountId'       => 'myplugin-admin-root',
    ) ) . ';', 'before' );
```

For the WordPress.org artifact, **bundle the compiled CSS** into your plugin's
`assets/css/dist/` (via `postcss-import` on `css/admin-ui.css`, plus
`chrome.css`) and enqueue *that* — do **not** ship `vendor/carticy/admin-ui`
inside the zip.

### 4. Mount (JS)

```js
import { render } from '@wordpress/element';
import { adminUiRoot } from '@carticy/admin-ui';

const boot = window.mypluginAdmin || {};
const root = document.getElementById( boot.mountId || 'myplugin-admin-root' );
if ( root ) {
    adminUiRoot( root, { page: 'myplugin' } ); // adds .cv-root (+ data-page)
    root.classList.add( 'cv-root--app' );       // full-bleed app surface
    render( <App />, root );
}
```

The PHP outputs only `<div id="myplugin-admin-root"></div>` for the screen.

---

## Taking over the wp-admin page (recommended for full screens)

A Carticy screen should own the whole inner page, not float as a boxed island
on wp-admin's gray. Three pieces:

1. **Mount markup:** the wrapper gets `cv-root cv-root--app` (full-bleed
   surface) and your app renders a `cv-page` (centered, max-width) inside it.
2. **Body class + chrome.css:** add `cv-takeover` via `admin_body_class` on
   your screens only, and enqueue `css/chrome.css`. It removes wp-admin's
   content gutters, paints the full content column with the app surface (so a
   tall admin sidebar never reveals gray below short pages), hides `#wpfooter`,
   and hides stray third-party notices — all gated by the body class, so the
   rest of wp-admin is untouched.
3. **Notice suppression (PHP):** on your screens run
   `remove_all_actions( 'admin_notices' ); remove_all_actions( 'all_admin_notices' );`
   from `in_admin_header` at a late priority; surface your own messages inside
   the app with the `Banner` component.

The admin sidebar and admin bar stay visible — the takeover is the inner page
only. Inside it, use cv-* components for EVERYTHING (tabs, tables, buttons,
fields, badges); a screen that falls back to WP-native tab/table styles is not
done.

---

## Component reference

All components are functional, accept `className` (merged) and pass unknown
props through to the root element. Import from `@carticy/admin-ui`.

**Mount**
- `adminUiRoot( element, { page } )` — adds `cv-root` (and `data-page`) to the
  mount element. Call before `render`.

**Actions & feedback**
- `Button({ variant: 'primary'|'secondary'|'tertiary'|'ghost' = 'secondary', size?: 'sm', block?, loading?, icon?, type? = 'button', ...rest })` — primary = near-black; violet is never a button background.
- `Spinner({ ...rest })` — inline spinner; used inside `Button` when `loading`.
- `Banner({ tone: 'info'|'success'|'warning'|'critical' = 'info', title?, icon?, actions?, children })` — in-app notice; `critical` gets `role="alert"`.

**Containers & metrics**
- `Card({ variant?: 'critical'|'active'|'locked', size?, flush?, clickable?, ...rest })` — `flush` removes inner padding (e.g. to host a `Table`).
- `StatCard({ value, label, sublabel?, accent?, onClick? })` — a single metric tile; `accent` tints the value violet; `onClick` makes the whole card a button.
- `SectionHeader({ title, meta? })` — section title with an optional right-side node (a filter control, a Button…).
- `StatusPill({ status, children })` — small status dot+label; `status` maps to `cv-status--{status}` (e.g. `connected`, `expired`).
- `Chip({ tone: 'pos'|'neg'|'warn'|'flat'|'first' = 'flat', children })` — compact tabular tag.

**Navigation**
- `Tabs({ tabs: [{ id, label, count?, disabled?, severity? }], activeId, onChange })` — underline tabs; `onChange(id)`. (For page-to-page nav, point `onChange` at a URL change; for in-screen sections, switch local state.)

**Forms**
- `TextField({ label?, help?, error?, ...inputProps })` / `TextareaField({ ... })` — `label` is optional; omit it for a bare control (e.g. an inline filter).
- `SelectField({ label?, help?, error?, options: [{ value, label, disabled? }], ...selectProps })`.
- `Toggle({ size?, indeterminate?, ...checkboxProps })` — pass `checked` + `onChange`.
- `ToggleRow({ label, ...toggleProps })` — a labelled full-width toggle row.

**Overlays & empty**
- `Modal({ open, onClose, title?, size?: 'sm'|'md'|'lg' = 'md', footer?, dismissible? = true, children })` — scrim + dialog; closes on Esc / scrim click when dismissible.
- `EmptyState({ icon?, title?, actions?, meta?, children })` — `children` is the description paragraph.

**Tables & bulk (data screens)**
- `Table({ columns: [{ key, header, render?(row), className?, headerClassName? }], rows, getRowId? = r => r.id, selectable?, selectedIds?, onToggleSelect?(id), renderRowExtra?(row, colSpan), emptyLabel?, ...rest })` — `render` returns the cell node; `renderRowExtra` adds a full-width row below (detail panels / inline forms). Selection state is owned by the consumer.
- `SearchBar({ value, onChange(value), onSubmit(value), onClear?, placeholder?, submitLabel?, clearLabel? })` — keep the typed value separate from the applied query (submit re-queries).
- `BulkActionBar({ label, children })` — the strip above a table when rows are selected; render it conditionally, pass action Buttons as children.

**Onboarding**
- `Stepper({ steps: [{ id, label }], activeId })` — numbered step rail with completed/active states.
- `useServerOnboarding( path, { autoFetch? } )` — see below.

---

## Scoping doctrine (load-bearing)

Every token and global reset is scoped to `.cv-root` — never `:root`, never
`html`/`body` — so multiple Carticy plugins (and versions of this package) can
coexist on one wp-admin without leaking styles. Therefore:

1. Add `cv-root` to your mount element (via `adminUiRoot`).
2. Enqueue the CSS under **plugin-unique handles** with **your** version
   string, never a shared handle.

Violet (`--cv-accent`) is the brand accent, used sparingly (active tab,
toggle-on, focus ring, plan pill) — never a button background. Primary actions
are near-black. Our components use inline SVG / Lucide-style icons; WP-native
shells (`.notice`, PHP modals) keep dashicons — that hybrid is deliberate.

---

## Onboarding framework

`useServerOnboarding( '/myplugin/v1/onboarding' )` implements the SiteVitals
pattern: the server owns the state string and validates every transition; the
client renders the current state and requests transitions (`transition(
'step2_viewing', payload )`). A "complete" state must mean the server verified
it — never client-side click-through progress.

---

## Common pitfalls

1. **No externals → broken React.** If `@wordpress/element` isn't an external,
   webpack bundles a second React and you get "invalid hook call" / a blank
   mount. The three externals in the Build setup are mandatory.
2. **Wrong preset-react runtime.** Use `runtime: 'classic'` +
   `pragma: 'wp.element.createElement'`. The automatic runtime emits
   `import 'react'`, which isn't installed.
3. **Missing script deps.** Register the bundle with
   `array( 'wp-element', 'wp-api-fetch', 'wp-i18n' )` so the globals exist
   before it runs.
4. **CSS order / shared handles.** Enqueue tokens → components → chrome, each
   with a plugin-unique handle and your plugin version.
5. **Forgot `cv-root`.** Nothing is styled unless the mount has `cv-root`
   (use `adminUiRoot`). Add `cv-root--app` + the `cv-takeover` body class for
   the full-bleed takeover.
6. **Shipping `vendor/` to WP.org.** Bundle the compiled CSS into
   `assets/css/dist/` and enqueue that; never ship `vendor/carticy/admin-ui`.
7. **Updating the package.** Edit the canonical source, push to
   `github.com/carticy-dev/admin-ui`, then `composer update carticy/admin-ui`
   in each plugin. Never hand-edit `vendor/carticy/admin-ui` in a plugin — the
   next `composer install` reverts it.

---

## Source of truth

The design language derives from the SiteVitals v2 redesign. Product-specific
mappings (backend slugs → labels) stay in each product; only the visual system
lives here. This repo is the canonical copy for all Carticy plugins — when the
v2 source evolves, port changes here deliberately and push to GitHub.
