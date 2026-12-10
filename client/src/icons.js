/*
 * Icons of the admin: Lucide (https://lucide.dev, ISC licence), the set our other
 * projects use too. Only the icons listed here are bundled; add an import and an
 * entry to use another one. icon(name) returns the SVG markup, <AlIcon name> renders it.
 */
import check from 'lucide-static/icons/check.svg?raw';
import gripVertical from 'lucide-static/icons/grip-vertical.svg?raw';
import save from 'lucide-static/icons/save.svg?raw';
import rocket from 'lucide-static/icons/rocket.svg?raw';
import pencil from 'lucide-static/icons/pencil.svg?raw';
import eye from 'lucide-static/icons/eye.svg?raw';
import chevronDown from 'lucide-static/icons/chevron-down.svg?raw';
import chevronRight from 'lucide-static/icons/chevron-right.svg?raw';
import listTree from 'lucide-static/icons/list-tree.svg?raw';
import network from 'lucide-static/icons/network.svg?raw';
import contact from 'lucide-static/icons/contact.svg?raw';
import folderOpen from 'lucide-static/icons/folder-open.svg?raw';
import panelLeftClose from 'lucide-static/icons/panel-left-close.svg?raw';
import panelLeftOpen from 'lucide-static/icons/panel-left-open.svg?raw';
import list from 'lucide-static/icons/list.svg?raw';
import filter from 'lucide-static/icons/filter.svg?raw';
import plus from 'lucide-static/icons/plus.svg?raw';
import ellipsis from 'lucide-static/icons/ellipsis.svg?raw';
import x from 'lucide-static/icons/x.svg?raw';
import image from 'lucide-static/icons/image.svg?raw';
import chartLine from 'lucide-static/icons/chart-line.svg?raw';
import users from 'lucide-static/icons/users.svg?raw';
import archive from 'lucide-static/icons/archive.svg?raw';
import settings from 'lucide-static/icons/settings.svg?raw';
import globe from 'lucide-static/icons/globe.svg?raw';
import database from 'lucide-static/icons/database.svg?raw';
import star from 'lucide-static/icons/star.svg?raw';
import layoutDashboard from 'lucide-static/icons/layout-dashboard.svg?raw';
import file from 'lucide-static/icons/file.svg?raw';
import fileText from 'lucide-static/icons/file-text.svg?raw';
import folder from 'lucide-static/icons/folder.svg?raw';
import folderPlus from 'lucide-static/icons/folder-plus.svg?raw';
import upload from 'lucide-static/icons/upload.svg?raw';
import search from 'lucide-static/icons/search.svg?raw';
import layoutGrid from 'lucide-static/icons/layout-grid.svg?raw';
import monitor from 'lucide-static/icons/monitor.svg?raw';
import tablet from 'lucide-static/icons/tablet.svg?raw';
import smartphone from 'lucide-static/icons/smartphone.svg?raw';
import logOut from 'lucide-static/icons/log-out.svg?raw';
import user from 'lucide-static/icons/user.svg?raw';
import externalLink from 'lucide-static/icons/external-link.svg?raw';
import trash2 from 'lucide-static/icons/trash-2.svg?raw';
import copy from 'lucide-static/icons/copy.svg?raw';
import loaderCircle from 'lucide-static/icons/loader-circle.svg?raw';
import triangleAlert from 'lucide-static/icons/triangle-alert.svg?raw';
import ban from 'lucide-static/icons/ban.svg?raw';
import languages from 'lucide-static/icons/languages.svg?raw';
import columns2 from 'lucide-static/icons/columns-2.svg?raw';
import cornerUpRight from 'lucide-static/icons/corner-up-right.svg?raw';
import bookOpen from 'lucide-static/icons/book-open.svg?raw';
import newspaper from 'lucide-static/icons/newspaper.svg?raw';
import calendar from 'lucide-static/icons/calendar.svg?raw';
import circleHelp from 'lucide-static/icons/circle-help.svg?raw';
import download from 'lucide-static/icons/download.svg?raw';
import house from 'lucide-static/icons/house.svg?raw';
import fileSymlink from 'lucide-static/icons/file-symlink.svg?raw';

const SOURCES = {
  'check': check,
  'grip-vertical': gripVertical,
  'save': save,
  'rocket': rocket,
  'pencil': pencil,
  'eye': eye,
  'chevron-down': chevronDown,
  'chevron-right': chevronRight,
  'list-tree': listTree,
  'network': network,
  'contact': contact,
  'folder-open': folderOpen,
  'panel-left-close': panelLeftClose,
  'panel-left-open': panelLeftOpen,
  'list': list,
  'filter': filter,
  'plus': plus,
  'ellipsis': ellipsis,
  'x': x,
  'image': image,
  'chart-line': chartLine,
  'users': users,
  'archive': archive,
  'settings': settings,
  'globe': globe,
  'database': database,
  'star': star,
  'layout-dashboard': layoutDashboard,
  'file': file,
  'file-text': fileText,
  'folder': folder,
  'folder-plus': folderPlus,
  'upload': upload,
  'search': search,
  'layout-grid': layoutGrid,
  'monitor': monitor,
  'tablet': tablet,
  'smartphone': smartphone,
  'log-out': logOut,
  'user': user,
  'external-link': externalLink,
  'trash-2': trash2,
  'copy': copy,
  'loader-circle': loaderCircle,
  'triangle-alert': triangleAlert,
  'ban': ban,
  'languages': languages,
  'columns-2': columns2,
  'corner-up-right': cornerUpRight,
  'book-open': bookOpen,
  'newspaper': newspaper,
  'calendar': calendar,
  'circle-help': circleHelp,
  'download': download,
  'house': house,
  'file-symlink': fileSymlink,
};

// Silverstripe's menu_icon_class names → Lucide (sections of the main menu).
export const MENU_ICONS = {
  'font-icon-sitemap': 'network',
  'font-icon-image': 'image',
  'font-icon-chart-line': 'chart-line',
  'font-icon-torsos-all': 'users',
  'font-icon-torso': 'contact',
  'font-icon-box': 'archive',
  'font-icon-cog': 'settings',
  'font-icon-globe-1': 'globe',
  'font-icon-globe': 'globe',
  'font-icon-database': 'database',
  'font-icon-circle-star': 'star',
  'font-icon-block-layout': 'layout-dashboard',
  'font-icon-p-alt': 'file-text',
};

// Page type icons (cms_icon_class) → Lucide, for the page tree.
export const PAGE_ICONS = {
  'font-icon-page': 'file',
  'font-icon-p-redirect': 'corner-up-right',
  'font-icon-p-virtual': 'file-symlink',
  'font-icon-p-error': 'triangle-alert',
  'font-icon-p-home': 'house',
  'font-icon-p-archive': 'archive',
  'font-icon-book-open': 'book-open',
  'font-icon-news': 'newspaper',
  'font-icon-search': 'search',
  'font-icon-torsos-all': 'users',
  'font-icon-calendar': 'calendar',
  'font-icon-help-circled': 'circle-help',
  'font-icon-down-circled': 'download',
  'font-icon-block-layout': 'layout-dashboard',
};

/**
 * An icon given by CSS classes (a page type's cms_icon_class, a section's
 * menu_icon_class, a block's icon), as HTML:
 * - a class with a Lucide counterpart in `map`: that SVG;
 * - another class of Silverstripe's icon font (font-icon-…): its glyph;
 * - any other class (icon modules, e.g. stevenpaw/stevens-silverstripe-icons with
 *   sp-icon-…): an empty element, so the module's CSS (a background image) shows;
 * - no class: the Lucide `fallback`.
 * The server's classes are kept on the element. `base` adds classes of the
 * caller (e.g. Wunderbaum's wb-icon).
 */
export function classIcon(classes, { map = PAGE_ICONS, fallback = 'file', base = '', tag = 'i', title = '' } = {}) {
  const list = typeof classes === 'string' ? classes.split(/\s+/).filter(Boolean) : [];
  const own = list.join(' ');
  const mapped = list.find((name) => name in map);
  // title: a tooltip (e.g. the page type); the icon stays hidden from screen readers.
  const tip = title ? ` title="${String(title).replace(/[&"<>]/g, (c) => `&#${c.charCodeAt(0)};`)}"` : '';
  const attrs = (extra) => `class="${[base, 'al-ico', extra, own].filter(Boolean).join(' ')}"${tip} aria-hidden="true"`;
  if (mapped) {
    return `<${tag} ${attrs('al-ico--svg')}>${icon(map[mapped])}</${tag}>`;
  }
  if (list.some((name) => name.startsWith('font-icon-'))) {
    return `<${tag} ${attrs('al-ico--font')}></${tag}>`;
  }
  if (list.some((name) => !['record-icon', 'jstree-pageicon'].includes(name))) {
    return `<${tag} ${attrs('al-ico--css')}></${tag}>`;
  }
  return `<${tag} ${attrs('al-ico--svg')}>${icon(fallback)}</${tag}>`;
}

/**
 * A tree node icon as HTML for Wunderbaum (see classIcon()).
 */
export function treeIcon(classes, type = '') {
  if (typeof classes === 'string' && classes.startsWith('<')) {
    return classes;
  }
  return classIcon(classes, { base: 'wb-icon', title: type });
}

const cache = {};

/** SVG markup of an icon, sized by the font size (1em), hidden from screen readers. */
export function icon(name) {
  if (!(name in cache)) {
    const source = SOURCES[name];
    cache[name] = source
      ? source
        .replace(/<!--[\s\S]*?-->/g, '')
        .replace(/\s*\n\s*/g, ' ')
        .replace(/width="24" height="24"/, 'width="1em" height="1em" aria-hidden="true" focusable="false"')
        .replace('class="lucide', 'class="al-icon lucide')
        .trim()
      : '';
  }
  return cache[name];
}
