<?php

register_shutdown_function(static function (): void {
    file_put_contents(getenv('INCLUDED_FILES_REPORT'), implode("\n", get_included_files()));
});
