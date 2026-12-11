/** Admin UI Tailwind build config.
 * Rebuild:
 *   npx tailwindcss@3.4.17 -c tailwind.admin.config.js -i admin/assets/tailwind.input.css -o admin/assets/tailwind.css --minify
 */
module.exports = {
  content: ['./admin/**/*.php'],
  theme: { extend: {} },
  plugins: [],
};
