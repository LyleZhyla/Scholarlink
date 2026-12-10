/** @type {import('tailwindcss').Config} */
module.exports = {
  content: [
    "./*.php",
    "./*.html",
    "./student/**/*.php",
    "./internal_admin/**/*.php",
    "./external_admin/**/*.php",
    "./super_admin/**/*.php",
    "./includes/**/*.php",
    "./actions/**/*.php",
    "./assets/js/**/*.js",
  ],
  safelist: [
    // Dynamic status/tab colors interpolated in PHP (e.g. bg-{$t['color']}-50 in manage_applications.php)
    {
      pattern: /^(bg-(orange|blue|green|amber|red|emerald|purple|indigo|rose|slate)-50|text-(orange|blue|green|amber|red|emerald|purple|indigo|rose|slate)-700|border-(orange|blue|green|amber|red|emerald|purple|indigo|rose|slate)-500)$/,
    },
    'w-1/4', 'w-2/4', 'w-3/4', 'w-full',
  ],
  theme: {
    extend: {},
  },
  plugins: [],
};
