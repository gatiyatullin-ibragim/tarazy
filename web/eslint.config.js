import js from '@eslint/js';
import globals from 'globals';
import reactHooks from 'eslint-plugin-react-hooks';
import tseslint from 'typescript-eslint';

export default tseslint.config(
    { ignores: ['public/**', 'vendor/**', 'node_modules/**', 'bootstrap/ssr/**', 'storage/**'] },
    js.configs.recommended,
    ...tseslint.configs.strictTypeChecked,
    reactHooks.configs.flat.recommended,
    {
        files: ['resources/js/**/*.{ts,tsx}', 'vite.config.ts'],
        languageOptions: {
            globals: globals.browser,
            parserOptions: { projectService: true, tsconfigRootDir: import.meta.dirname },
        },
        rules: {
            '@typescript-eslint/restrict-template-expressions': ['error', { allowNumber: true }],
            'no-console': 'error',
        },
    },
    { files: ['eslint.config.js'], ...tseslint.configs.disableTypeChecked },
);
