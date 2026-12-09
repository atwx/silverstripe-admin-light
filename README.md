# atwx/silverstripe-admin-light

A lean admin for Silverstripe CMS 6. It serves `/admin` and renders the sections it
supports itself; every other section, and every request of the classic UI, is passed on
to the classic admin unchanged. Not feature complete yet.

## Installation

```bash
composer require atwx/silverstripe-admin-light:dev-main atwx/silverstripe-sitetree-light:dev-main
```

Without Packagist, add both repositories to the project's `composer.json` first:

```json
"repositories": [
    {"type": "vcs", "url": "https://github.com/atwx/silverstripe-admin-light"},
    {"type": "vcs", "url": "https://github.com/atwx/silverstripe-sitetree-light"}
]
```

The built client (`client/dist`) is part of the repository; no frontend build is needed.

Developed in [atwx/silverstripe-light-demo](https://github.com/atwx/silverstripe-light-demo) (private); this repository is a read-only mirror, updated on every release of the demo.

## Sections and the classic admin

`_config/takeover.yml` maps `/admin` to `AdminLight` (`take_over_admin: true`). The menu is
the classic one (`CMSMenu`, with permissions). The kind of a section comes from its
controller class; `light_sections` can override it (`classic` keeps a section in the classic
admin):

```yaml
Atwx\AdminLight\Control\AdminLight:
  light_sections:
    pages: pages        # page tree and editor
    archive: classic    # ArchiveAdmin is a ModelAdmin with its own list forms
```

- **pages**: `/admin/pages`, `/admin/pages/edit/show/{ID}` (same URLs as the classic admin).
- **form**: any `SingleRecordAdmin` (site settings, my profile). The section's own
  controller builds the form; its actions (`save` …) run on that controller like a classic
  form submission, with the values of the fields the light admin renders.
- **model**: any `ModelAdmin` (security, model admins). Lists and record forms use the
  classic URLs (`/admin/security/groups/EditForm/field/groups/item/3`, also nested). The
  server walks such a path through the real controller, `getEditForm()`, the GridField and
  its `GridFieldDetailForm` item request (`api/form`); record actions (`doSave`,
  `doDelete`, versioned actions) run on the item request. GridFields become data tables
  (`api/grid`, `api/grid-action`) driven by their own components: data columns, filter
  header, sortable header, paginator, detail form and action menu items.
- Everything else (reports, campaigns, files …) links to the classic admin, which keeps
  working at the same URLs. So do form submissions, schema, GridField and field requests
  of the classic UI (e.g. a searchable dropdown's `…/field/X/search`, sudo mode).

The light admin is open to every member who may see at least one admin section; each
section checks its controller's `canView()`, the pages API `required_permission`.

To keep the classic admin at `/admin`, set `take_over_admin: false` and the Director rule
`admin` back to `SilverStripe\Admin\AdminRootController`; the light admin is then at `/light`.

The functional spec is Silverstripe's own Behat suite, run against both admins (see
`tests/behat/README.md` in the demo project).

- Vue 3 shell (tree, form renderer, routing), about 30 KB of JavaScript of its own.
- Page tree from the `atwx/silverstripe-sitetree-light` index (JSON, level by level).
- Forms stay on the server: `getCMSFields()` / `getSettingsFields()` are sent as JSON
  (built on Silverstripe's own field schema). Validation, `saveInto()`, `write()`, publish
  and unpublish run on the server as usual.
- Field components are **ES modules loaded at runtime**: a module ships a file whose
  default export is a Vue component and registers it in YAML. Shared libraries (`vue`,
  `wunderbaum`, `admin-light`) come from one import map, so modules build independently
  (or need no build at all).
- The page's "Metadata" group (meta description, custom meta tags) gets its own tab.
- Fluent: locale switcher, localised titles and status flags in the tree.
- Elemental: blocks as one document (see below). Blocks stay Elemental DataObjects.
- Tiptap (ProseMirror) instead of TinyMCE for `HTMLEditorField`, storing the same HTML
  (including `[sitetree_link,id=…]` shortcodes).

## Field components

Lookup order for each field:

1. `components` config: PHP field class (subclasses match too), then the schema
   component name. The module is loaded with `import()` the first time a form needs it.
2. Built-in components: text, textarea, number/date/time inputs, checkbox, dropdown,
   option set, checkbox set, readonly values, literal and header fields, tabs, groups.
   `HTMLEditorField` falls back to an HTML source textarea.
3. A placeholder with a link to the classic admin. Such fields are **not submitted**,
   so their stored values stay unchanged.

Register a component:

```yaml
Atwx\AdminLight\Control\AdminLight:
  components:
    'SilverStripe\Forms\TreeDropdownField': 'atwx/silverstripe-admin-light:client/dist/fields/tree-dropdown.js'
    'My\Module\ColourField': 'my/module:client/dist/colour-field.js'
```

A component gets the props `field` (the schema node: `name`, `id`, `title`, `value`,
`source`, `data`, `readOnly`, `disabled`, `required`, ...), `modelValue` and `invalid`,
and emits `update:modelValue`. The value is posted form-encoded under the field name, so
the PHP field's `setSubmittedValue()` / `saveInto()` work unchanged. Set `holder: false`
on the component to render the label yourself.

From inside a module:

```js
import { get, post, injectStyle } from 'admin-light';  // API client, CSS helper
import { Modal, PagePicker } from 'admin-light';       // top-layer dialog, page tree picker
import { Wunderbaum } from 'wunderbaum';               // shared tree library
```

`client/src/fields/tree-dropdown.js` is the example: a page picker (lazy tree from the
index) for `TreeDropdownField`, with a plain select for non-page sources (groups).

### Field modules in this package

| Field | Module | Notes |
|---|---|---|
| `TreeDropdownField` | `tree-dropdown.js` | page picker from the tree index; plain select for other sources |
| `HTMLEditorField` | `html-editor.js` | Tiptap: paragraphs, headings, bold/italic, lists, quote, links to pages (shortcodes) or URLs. No images/embeds/tables yet |
| `GridField` on `has_many` | `relation-list.js` | inline list, item fields from the item's `getCMSFields()`, sorted by `Sort`/`SortOrder` |
| `GridField` on `many_many` | `relation-list.js` | ordered selection, sorted by a `SortOrder`/`Sort` extra field |
| any other `GridField` | `grid-table.js` | read-only table of its data columns (e.g. dependent pages, Fluent's locales); pages open in the light admin |
| `UploadField` (single) | `image-field.js` | choose from recent images (search) or upload |
| `LinkField` | `link-field.js` | page / URL / e-mail / phone in a modal; saved right away like the React field |
| `SearchableDropdownField`, `SearchableMultiDropdownField`, `ListboxField` | `searchable-dropdown.js` | ARIA combobox; lazy loaded fields search through the field's own `search` endpoint, ListboxField options come inline
| `ElementalAreaField` | `elemental-area.js` | block editor |
| `GridField` in section/record forms | `data-table.js` | data table: filter panel (all filters visible), sortable columns, paging, row action menu, add |
| `ConfirmedPasswordField` | built in | password + confirmation (+ current password), "Change Password" toggle, live strength feedback |
| `PermissionCheckboxSetField` | built in | grouped permission checkboxes; inherited codes disabled with their origin |
| `SudoModePasswordField` | built in | sudo mode prompt; reloads the form after verification |

Server side these are `SchemaBuilder` extensions (`customFieldSchema`, `updateFieldSchema`)
plus small endpoints on `AdminLight`; `afterSubmitForm` saves relation values.

### Renderers

A `customFieldSchema` extension can set `renderer` on the node; a module registered under
that name in `components` then wins over the field class. This is how GridFields get
replaced one at a time: `GridFieldTableExtension` is the last extension and turns every
GridField nobody else described into `renderer: grid-table`. To render a specific GridField
differently (say Fluent's locale list with publish/copy actions), add an extension that runs
before it, describes that field and sets its own renderer:

```yaml
Atwx\AdminLight\Forms\SchemaBuilder:
  extensions:
    - My\Module\LocalesGridExtension   # sets renderer: 'my-locales'
Atwx\AdminLight\Control\AdminLight:
  components:
    'my-locales': 'my/module:client/dist/locales.js'
```

Links in cell HTML point to the classic admin; the table maps them (`mapAdminLink()`):
page links open the page here (in the linked locale, e.g. Fluent's locale list), Elemental
block links open the page with that block expanded, other admin links stay in the classic
admin. Field modules can open a page with `openPage(id, { locale, block })` from `admin-light`.

### Blocks (Elemental)

The page's `ElementalAreaField` becomes a document: blocks one below the other, a
"+" between blocks to add one of the allowed types, drag handle to reorder, duplicate,
delete, and publish a single changed block (unsaved changes of it are saved first). Each
block's form is its own `getCMSFields()`; "Save"/"Publish" on the page save all changed
blocks first, publishing goes through the page's ownership as usual.

All blocks show a header with a summary and expand to their form. A block can opt in to
show one field **inline** in the flow (the rest of its fields then sits under "Settings").
This is off by default for consistency:

```yaml
App\Elements\TextElement:
  admin_light_inline: Content
```

### Preview

"Split" / "Preview" in the bottom bar show the page's draft (`PreviewLink()?stage=Stage`, current
locale) next to or instead of the editor, at desktop, tablet or mobile width (scaled to fit); in Split, a handle between editor and preview
sets their widths (drag, arrow keys, double-click resets; remembered in the browser). The page tree has
the same kind of handle on its right edge (280–640px, default 320px).
It reloads after every save or block change and keeps its scroll position. Blocks are linked
both ways: working in a block scrolls the preview to it, clicking a block in the preview opens
it in the editor. Links in the preview do not navigate. In the preview (`?CMSPreview=1`) an
empty `<template data-al-element="ID">` goes before every block's holder, so this works with
any theme's `ElementHolder.ss` (one root element per block); the iframe is same-origin, so it
needs no script in the frontend.

Not yet: live preview of unsaved changes.

### Conditional fields

What entwine scripts do in the classic admin (show the parent page picker only for
sub-pages, the group list only for "only these groups"), is configuration here:

```yaml
Atwx\AdminLight\Control\AdminLight:
  show_if:
    ParentID: { ParentType: subpage }
```

## Page editor layout

Silverstripe describes a page with two forms, each with its own tabs (`getCMSFields()`:
"Main content", "Dependent pages", Fluent's "Localisation" …; `getSettingsFields()`:
"Settings"), plus the history. The classic admin shows them in two rows. A **layout
profile** (`Atwx\AdminLight\Layout\PageEditorLayout`, `_config/layout.yml`) maps them onto
one row instead, by Silverstripe's form and tab names:

```yaml
Atwx\AdminLight\Layout\PageEditorLayout:
  profile: mysite
  profiles:
    mysite:
      extends: default
      tabs:
        dependent: { menu: false }          # back into the row
        seo: { form: content, tab: SEO, menu: true }
      moves:
        content:
          Metadata: { tab: Metadata, unwrap: true }   # a field (here a toggle) as a tab of its own
          ElementalArea: { tab: Main }      # within its own tab: put last
      actions:
        menu: [unpublish]                   # into "More options"
        main: []                            # out of it
        hidden: []
```

- `tabs`: key → `{form: content|settings|history, tab, title, menu}`; the order is the order
  on screen, `menu: true` puts a tab into the row's "More tabs" menu (a chosen one joins the
  row while it is shown), `null` removes an inherited entry.
- Tabs a profile does not name are appended (`unknown: tabs|menu`), so tabs added by modules
  or Silverstripe updates never vanish.
- `moves` happen before the form is built; fields keep their names, so saving is unaffected.
  A move into the tab the field is in already puts it last; the default profile does that
  with the blocks (`ElementalArea`), so they come after the page's other fields. A block
  relation with another name needs its own entry.
- The default profile: Content, Metadata, Settings in the row; Dependent pages, Localisation
  and History in the menu. `profile: classic` keeps the classic two rows.

Renamed tabs keep Silverstripe's title in `data-title`, tabs keep the classic IDs
(`tab-Root_Main`), so the Behat layer finds them either way. Run the upstream features with
`LAYOUT=classic` to check that a deviation comes from the layout only (tests/behat/README.md).

## Skins and theming

All colours, fonts, radii and a few sizes are CSS custom properties (`--al-*`, list and
defaults at the top of `client/src/style.css`). A **skin** sets them; the default
`classic` is close to the classic Silverstripe admin (light menu under a blue head, green primary
actions, Helvetica 13px), `modern` is the earlier admin-light look (dark menu, form card).

```yaml
Atwx\AdminLight\Control\AdminLight:
  skin: classic                 # or modern, or your own name (see extra_css)
  theme:                        # single tokens, without the "--al-" prefix
    head-bg: '#3b1f5c'
    primary: '#7a2e8c'
    nav-width: 220px
    font: 'Inter, sans-serif'
  extra_css:                    # loaded after the admin's CSS
    - 'app/client/admin-light.css'
  include_leftandmain_css: true # also LeftAndMain.extra_requirements_css (default),
  leftandmain_css_exclude:      # except the classic admin's own UI (defaults:
    - 's2hub/'                  # silverstripe/, dnadesign/, symbiote/, tractorcow/)
```

Icons given as classes (page types' `cms_icon_class`, sections' `menu_icon_class`, blocks'
`icon`) show as Lucide icons where admin-light has a counterpart, as glyphs of the
Silverstripe icon font for other `font-icon-…` classes, and as an empty element for any
other class, so icon modules work through their CSS (e.g.
`stevenpaw/stevens-silverstripe-icons`, whose stylesheet comes in through
`LeftAndMain.extra_requirements_css`).

Main tokens: `font`, `font-size`, `bg`, `surface`, `border`, `text`, `muted`, `link`,
`accent` (focus, selection), `primary` (Save, Publish, Add new), `tab-active`,
`head-bg/-text/-muted` (head of the menu column), `nav-bg/-text/-hover/-active-bg/-active-text/-active-border`,
`actions-bg`, `form-bg/-border/-radius/-padding`, `danger`, `warn`, `ok`, `radius`.
Soft variants (`accent-soft`, `danger-soft` …) are mixed from these, so changing `accent`
is enough. A custom skin is a `html[data-skin="name"] { --al-…: … }` block in `extra_css`.

Keep the contrast of text and controls at WCAG AA (4.5:1 for text); the axe comparison of
the Behat run (tests/behat/README.md) checks the default skin.

## Not covered yet

In record forms: linking existing records to a relation (GridFieldAddExistingAutocompleter),
drag-and-drop sorting, bulk/import/export/print buttons. Multi-file uploads, MultiLinkField,
images/embeds/tables in the HTML editor, history, campaigns,
adding / duplicating / archiving pages, drag & drop in the tree, batch actions,
search. These fields show a placeholder and keep their values.

## Measured (demo seed, 380 pages, ddev, Chrome, same page)

| | classic `/admin` (with sitetree-light tree) | `/light` |
|---|---|---|
| form visible after reload | 1.3–1.4 s | 0.25–0.7 s |
| transferred | 1.5 MB, 38 requests | 0.17 MB, 8 requests |
| JavaScript (uncompressed) | 4.4 MB | 0.3 MB (Vue 0.18, Wunderbaum 0.11) |
| DOM nodes | 990 | 245 |
| switch page in the tree | ~225 ms | ~50 ms |

Page with 5 blocks (text, image + text, text, FAQ, testimonials), Elemental 6:

| | classic `/admin` (Elemental React editor) | `/light` |
|---|---|---|
| blocks visible after reload | 1.5–1.7 s (block list, collapsed) | 0.4–0.7 s (text blocks editable inline) |
| transferred | 1.2 MB, 40 requests | 0.34 MB, 15 requests (incl. Tiptap) |
| JavaScript (uncompressed) | 3.3 MB | 0.7 MB (Tiptap 0.4) |
| DOM nodes | 1019 | 383 |

## Development

```bash
ddev exec --dir /var/www/html/modules/silverstripe-admin-light yarn install
ddev exec --dir /var/www/html/modules/silverstripe-admin-light yarn build
# icon font CSS from silverstripe/admin (only after admin updates)
ddev exec --dir /var/www/html/modules/silverstripe-admin-light yarn icons
```

`client/dist` is committed, deployments need no Node build.
