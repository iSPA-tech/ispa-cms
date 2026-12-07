<?php

declare(strict_types=1);

namespace Cms\Core\Console\Commands;

use Cms\Core\Support\ApiSchema\OpenApiGenerator;
use Illuminate\Console\Command;

/**
 * Writes the OpenAPI 3.1 document of the admin and versioned public APIs, generated from the route table, the
 * FormRequest rules and the admin resource definitions. Generated on demand; the output is never committed.
 */
class OpenApiGenerateCommand extends Command
{
    protected $signature = 'cms:openapi
        {--output= : File to write the JSON document to (default: stdout)}
        {--with-projects : Include routes whose controller belongs to a project (PJ\\ namespace)}
        {--pattern= : Regular expression of the route URIs in scope (default: core.openapi.uri_pattern)}
        {--stats : Print coverage counters to stderr}';

    protected $description = 'Generate the OpenAPI 3.1 document of the admin and public APIs.';

    /** Generate and write the document. */
    public function handle(OpenApiGenerator $generator): int
    {
        $document = $generator->generate([
            'with_projects' => (bool) $this->option('with-projects'),
            'uri_pattern' => $this->option('pattern') ?: null,
        ]);
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $output = $this->option('output');
        if (is_string($output) && $output !== '') {
            file_put_contents($output, $json.PHP_EOL);
            $this->info('OpenAPI document written to '.$output.'.');
        } else {
            $this->line($json);
        }

        if ($this->option('stats') || (is_string($output) && $output !== '')) {
            foreach ($generator->stats() as $name => $value) {
                $this->getOutput()->getErrorStyle()->writeln(str_pad($name, 26).$value);
            }
        }

        return self::SUCCESS;
    }
}
