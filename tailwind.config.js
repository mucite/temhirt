/** Tailwind v4 PostCSS-based — no JS theme block needed.
 *  All design tokens live in resources/css/app.css under @theme.
 *  This file just declares which files Tailwind scans for classes.
 */
export default {
  content: [
    "./resources/views/**/*.blade.php",
    "./resources/js/**/*.js",
    "./app/**/*.php",
  ],
};
