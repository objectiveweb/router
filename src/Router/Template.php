<?php

namespace Objectiveweb\Router;

/**
 * Template class for rendering PHP templates with optional layouts.
 */
class Template
{
    public function __construct(
        private string $_root,
        private string $_template,
        private array $_data = [],
        private ?string $_layout = null,
        private ?\Objectiveweb\Router $_router = null
    ) {
        $this->_template = self::resolveFile($this->_root, $_template)
            ?? throw new \RuntimeException("Cannot read template {$_template}", 500);
    }

    public static function isReadable(string $root, string $name): bool
    {
        return self::resolveFile($root, $name) !== null;
    }

    private static function resolveFile(string $root, string $name, string $directory = ''): ?string
    {
        $name = ltrim($name, '/');
        if (
            str_contains($name, "\0")
            || str_contains($name, '\\')
            || preg_match('/^[a-zA-Z]:/', $name)
            || array_intersect(explode('/', $name), ['', '.', '..'])
        ) {
            return null;
        }

        $root = realpath($root);
        if ($root === false || !is_dir($root)) {
            return null;
        }

        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $file = realpath($prefix . $directory . $name . '.php');

        return $file !== false && str_starts_with($file, $prefix) && is_file($file) && is_readable($file)
            ? $file
            : null;
    }

    public function url(?string $path = null): string
    {
        if ($this->_router === null) {
            throw new \LogicException(
                'Template URL generation requires a Template created by Router::template()'
            );
        }

        return $this->_router->url($path);
    }

    /**
     * Render the template and optional layout.
     *
     * @throws \Throwable If template or layout execution fails.
     */
    public function render(): string
    {
        $_contents = $this->renderFile($this->_template, $this->_data);

        if ($this->_layout === null) {
            return $_contents;
        }

        $layout = self::resolveFile($this->_root, $this->_layout, '_layouts/')
            ?? throw new \RuntimeException("Cannot read layout {$this->_layout}", 500);

        return $this->renderFile(
            $layout,
            [
                ...$this->_data,
                '_contents' => $_contents,
            ]
        );
    }

    /**
     * Render one PHP file with an isolated output buffer.
     *
     * Template data cannot overwrite local renderer variables.
     */
    private function renderFile(string $__file, array $__data): string
    {
        extract($__data, EXTR_SKIP);

        $bufferLevel = ob_get_level();
        ob_start();

        try {
            include $__file;

            // If template code opened additional buffers without closing them,
            // flush those into our rendering buffer before collecting it.
            while (ob_get_level() > $bufferLevel + 1) {
                ob_end_flush();
            }

            return (string) ob_get_clean();
        } catch (\Throwable $exception) {
            // Restore exactly the buffer depth that existed before rendering.
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            throw $exception;
        }
    }
}
