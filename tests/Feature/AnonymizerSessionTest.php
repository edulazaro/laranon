<?php

namespace EduLazaro\Laranon\Tests\Feature;

use DateTimeImmutable;
use EduLazaro\Laranon\Anonymizer;
use EduLazaro\Laranon\Laranon;
use EduLazaro\Laranon\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class AnonymizerSessionTest extends TestCase
{
    public function test_a_string_round_trips(): void
    {
        $anon = Anonymizer::create();

        $text = $anon->anonymize('El DNI de María López es 12345678Z.');

        $this->assertStringNotContainsString('María', $text);
        $this->assertStringNotContainsString('12345678Z', $text);
        $this->assertSame('El DNI de María López es 12345678Z.', $anon->restore($text));
    }

    public function test_one_map_is_shared_across_calls(): void
    {
        $anon = Anonymizer::create();

        // "María" first appears here...
        $a = $anon->anonymize('Comparece Juan Pérez y María López.');
        // ...and alone in a later, separate call: must reuse the SAME token.
        $b = $anon->anonymize('María confirmó los datos.');

        // Juan=PER_M_1, María=PER_F_2 in the first string; the second reuses PER_F_2.
        $this->assertStringContainsString('«PER_F_2»', $a);
        $this->assertStringContainsString('«PER_F_2»', $b);

        $this->assertSame('María confirmó los datos.', $anon->restore($b));
    }

    public function test_list_of_strings(): void
    {
        $anon = Anonymizer::create();

        [$a, $b] = $anon->anonymize(['DNI 12345678Z', 'correo maria@example.com']);

        $this->assertStringNotContainsString('12345678Z', $a);
        $this->assertStringNotContainsString('maria@example.com', $b);
        $this->assertSame('DNI 12345678Z', $anon->restore($a));
        $this->assertSame('correo maria@example.com', $anon->restore($b));
    }

    public function test_structure_with_a_single_key(): void
    {
        $anon = Anonymizer::create();

        $messages = [
            ['role' => 'system', 'content' => 'Eres el asistente del caso.'],
            ['role' => 'user', 'content' => '¿Cuánto reclama María López?'],
        ];

        $out = $anon->anonymize($messages, 'content');

        // role is never touched; content is anonymized.
        $this->assertSame('system', $out[0]['role']);
        $this->assertStringNotContainsString('María', $out[1]['content']);

        // Reverse the assistant reply built on the same session.
        $reply = '«PER_F_1» «AP_1» reclama 4.000 €.';
        $this->assertSame('María López reclama 4.000 €.', $anon->restore($reply));
    }

    public function test_nested_dot_key(): void
    {
        $anon = Anonymizer::create();

        $items = [['payload' => ['text' => 'Titular: María López']]];

        $out = $anon->anonymize($items, 'payload.text');

        $this->assertStringNotContainsString('María', $out[0]['payload']['text']);
        $this->assertSame('Titular: María López', $anon->restore($out[0]['payload']['text']));
    }

    public function test_wildcard_key_covers_tool_call_arguments(): void
    {
        $anon = Anonymizer::create();

        $messages = [[
            'role' => 'assistant',
            'tool_calls' => [
                ['name' => 'buscar', 'arguments' => 'nombre: María López'],
                ['name' => 'buscar', 'arguments' => 'dni: 12345678Z'],
            ],
        ]];

        $out = $anon->anonymize($messages, 'tool_calls.*.arguments');

        $this->assertStringNotContainsString('María', $out[0]['tool_calls'][0]['arguments']);
        $this->assertStringNotContainsString('12345678Z', $out[0]['tool_calls'][1]['arguments']);
        // Tool names are left alone.
        $this->assertSame('buscar', $out[0]['tool_calls'][0]['name']);

        // Deanonymize the args symmetrically before running the tool.
        $back = $anon->restore($out, 'tool_calls.*.arguments');
        $this->assertSame('nombre: María López', $back[0]['tool_calls'][0]['arguments']);
        $this->assertSame('dni: 12345678Z', $back[0]['tool_calls'][1]['arguments']);
    }

    public function test_multiple_keys_and_missing_keys(): void
    {
        $anon = Anonymizer::create();

        $items = [
            ['content' => 'María López', 'extra' => 'DNI 12345678Z'],
            ['content' => 'Juan Ruiz'], // sin 'extra': no debe romper
        ];

        $out = $anon->anonymize($items, ['content', 'extra']);

        $this->assertStringNotContainsString('María', $out[0]['content']);
        $this->assertStringNotContainsString('12345678Z', $out[0]['extra']);
        $this->assertStringNotContainsString('Juan', $out[1]['content']);
        $this->assertArrayNotHasKey('extra', $out[1]);
    }

    public function test_one_message_is_taken_like_a_list_of_one(): void
    {
        $message = [
            'role' => 'assistant',
            'content' => 'Mi DNI es 12345678Z',
            'tool_calls' => [['name' => 'find', 'arguments' => '{"dni":"12345678Z"}']],
        ];
        $keys = ['content', 'tool_calls.*.arguments'];

        $anon = Anonymizer::create();
        $sent = $anon->anonymize($message, $keys);

        $this->assertSame('Mi DNI es «DNI_1»', $sent['content']);
        $this->assertSame('{"dni":"«DNI_1»"}', $sent['tool_calls'][0]['arguments']);
        $this->assertSame([$sent], Anonymizer::create()->anonymize([$message], $keys));

        foreach (['restore', 'restoreJson'] as $method) {
            $this->assertSame($message, $anon->{$method}($sent, $keys));
        }

        $this->assertSame($sent['tool_calls'][0], $anon->anonymizeJson($message['tool_calls'][0], 'arguments'));
    }

    public function test_one_message_and_the_ones_inside_it(): void
    {
        $sent = Anonymizer::create()->anonymize([
            'content' => 'DNI 12345678Z',
            'reply' => ['content' => 'Correo maria@example.com'],
        ], 'content');

        $this->assertSame(['content' => 'DNI «DNI_1»', 'reply' => ['content' => 'Correo «EMAIL_1»']], $sent);
    }

    public function test_a_wildcard_reaches_the_values_of_one_record(): void
    {
        $sent = Anonymizer::create()->anonymize(['dni' => '12345678Z', 'mails' => ['maria@example.com'], 'age' => 40], '*');

        $this->assertSame(['dni' => '«DNI_1»', 'mails' => ['«EMAIL_1»'], 'age' => 40], $sent);
    }

    public function test_a_filtered_list_with_gaps_in_its_keys(): void
    {
        $messages = [5 => ['content' => 'DNI 12345678Z'], 9 => ['content' => 'Correo maria@example.com']];

        $this->assertSame(
            [5 => ['content' => 'DNI «DNI_1»'], 9 => ['content' => 'Correo «EMAIL_1»']],
            Anonymizer::create()->anonymize($messages, 'content'),
        );
    }

    /**
     * @return array<string, array{0: array, 1: string|null, 2: string}>
     */
    public static function objectsInTheWay(): array
    {
        $message = (object) ['content' => 'DNI 12345678Z'];

        return [
            'a list of objects' => [[$message], 'content', '[0]'],
            'an object among arrays' => [[['content' => 'Hola'], $message], 'content', '[1]'],
            'an object on the way to the key' => [[['message' => $message]], 'message.content', '[0.message]'],
            'an object where the text should be' => [['content' => $message], 'content', '[content]'],
            'a list without keys' => [['Hola', $message], null, '[1]'],
        ];
    }

    #[DataProvider('objectsInTheWay')]
    public function test_an_object_throws_instead_of_going_out_in_the_clear(array $input, ?string $keys, string $where): void
    {
        foreach (['anonymize', 'anonymizeJson', 'restore', 'restoreJson'] as $method) {
            try {
                Anonymizer::create()->{$method}($input, $keys);
                $this->fail("{$method}() skipped an object without a word.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('[stdClass], at ' . $where, $e->getMessage());
                $this->assertStringNotContainsString('12345678Z', $e->getMessage());
            }
        }
    }

    public function test_an_object_that_no_key_points_to_is_left_alone(): void
    {
        $message = ['content' => 'DNI 12345678Z', 'sent_at' => new DateTimeImmutable('2026-12-22')];

        $this->assertSame(['content' => 'DNI «DNI_1»'] + $message, Anonymizer::create()->anonymize($message, 'content'));
        $this->assertSame([['content' => 'DNI «DNI_1»'] + $message], Anonymizer::create()->anonymize([$message], 'content'));
    }

    public function test_full_chat_turn_flow(): void
    {
        $anon = Anonymizer::create();

        // 1. Prompt: anonymize the content of every message with one session.
        $messages = [
            ['role' => 'system', 'content' => 'Asistente del caso.'],
            ['role' => 'user', 'content' => '¿Cuánto reclama María López y su DNI?'],
        ];
        $messages = $anon->anonymize($messages, 'content');
        $this->assertStringNotContainsString('María', $messages[1]['content']);

        // 2. Tool result (real PII from DB) added and anonymized with the same map.
        $toolResult = ['nombre' => 'María López', 'dni' => '12345678Z', 'importe' => 4000];
        $messages[] = ['role' => 'tool', 'content' => json_encode($toolResult, JSON_UNESCAPED_UNICODE)];
        $messages = $anon->anonymize($messages, 'content');
        $this->assertStringNotContainsString('12345678Z', $messages[2]['content']);

        // 3. Model reply (tokens only) -> restore for the user.
        $reply = '«PER_F_1» «AP_1» reclama 4.000 € y su DNI es «DNI_1».';
        $this->assertSame(
            'María López reclama 4.000 € y su DNI es 12345678Z.',
            $anon->restore($reply),
        );
    }

    public function test_anonymizing_an_already_anonymized_text_changes_nothing(): void
    {
        $anon = Anonymizer::create();
        $clear = 'Escribe a Juan García, DNI 12345678Z.';

        $once = $anon->anonymize([['role' => 'user', 'content' => $clear]], 'content');
        $twice = $anon->anonymize($once, 'content');

        $this->assertSame($once, $twice);
        $this->assertSame($clear, $anon->restore($twice[0]['content']));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function valuesThatNeedEscaping(): array
    {
        return [
            'DNI split by a line break' => ["DNI 12345678\nZ del cliente", "12345678\nZ"],
            'phone split by a line break' => ["Teléfono 600 123\n123 del cliente", "600 123\n123"],
            'phone split by tabs' => ["Teléfono 600\t123\t123 del cliente", "600\t123\t123"],
            'case number split by a line break' => ["NIG: 28079 00 1\n2023 0012345 del juzgado", "28079 00 1\n2023 0012345"],
            'URL with a backslash' => ['Ver https://example.com/a\\d?x=1 ahora', 'https://example.com/a\\d?x=1'],
        ];
    }

    #[DataProvider('valuesThatNeedEscaping')]
    public function test_restore_json_keeps_tool_arguments_valid(string $text, string $value): void
    {
        $anon = Anonymizer::create();
        $anon->anonymize($text);
        $token = (string) array_key_first($anon->map()->entries());

        $calls = [['id' => 'call_1', 'function' => ['arguments' => '{"query":"' . $token . '","limit":5}']]];
        $restored = $anon->restoreJson($calls, 'function.arguments');

        $this->assertSame(['query' => $value, 'limit' => 5], json_decode($restored[0]['function']['arguments'], true));
        $this->assertSame('call_1', $restored[0]['id']);

        // restore() still gives the literal value, for text a person reads.
        $this->assertSame($value, $anon->restore($token));
    }

    public function test_restore_json_escapes_a_known_entity_with_quotes(): void
    {
        $anon = app('laranon')->withEntities(['Bar "El Rey" SL'])->newSession();
        $anon->anonymize('Contrato con Bar "El Rey" SL hoy');

        $restored = $anon->restoreJson('{"query":"«ENT_1»"}');

        $this->assertSame(['query' => 'Bar "El Rey" SL'], json_decode($restored, true));
    }

    public function test_restore_json_equals_restore_when_nothing_needs_escaping(): void
    {
        $anon = Anonymizer::create();
        $json = '{"nota":"Peña/Núñez, ver https://example.com/a/b, DNI 12345678Z, María López, JOSÉ GARCÍA y José García"}';
        $sent = $anon->anonymize($json);

        $this->assertNotSame($json, $sent);
        $this->assertSame($anon->restore($sent), $anon->restoreJson($sent));
    }

    public function test_restore_json_finds_a_token_the_model_wrote_escaped(): void
    {
        $anon = Anonymizer::create();
        $anon->anonymize("DNI 12345678\nZ");

        $this->assertSame('{"query":"12345678\nZ"}', $anon->restoreJson('{"query":"\u00abDNI_1\u00bb"}'));
    }

    public function test_restore_json_reads_an_escaped_line_break_as_one(): void
    {
        $anon = Anonymizer::create();
        $anon->anonymize('El señor Juan García firma. DEMANDANTE: JUAN GARCÍA PÉREZ.');

        // "\nDEMANDANTE" is a line break and a word in capitals, not "nDEMANDANTE".
        $this->assertSame('{"q":"x\nDEMANDANTE: JUAN"}', $anon->restoreJson('{"q":"x\nDEMANDANTE: «PER_M_1»"}'));

        // A surrogate right after it is still a whole word.
        $faker = app('laranon')->strategy('faker')->newSession();
        $faker->anonymize('El demandante Juan García firma');
        $name = array_search('Juan', $faker->map()->entries(), true);

        $this->assertSame('{"q":"a\nJuan"}', $faker->restoreJson('{"q":"a\n' . $name . '"}'));
    }

    public function test_restore_json_keeps_json_inside_a_json_string_valid(): void
    {
        $anon = Anonymizer::create();
        $anon->anonymize("DNI 12345678\nZ");

        $outer = json_decode($anon->restoreJson(json_encode(['body' => json_encode(['dni' => '«DNI_1»'])])), true);

        $this->assertSame(['dni' => "12345678\nZ"], json_decode($outer['body'], true));
    }

    public function test_restore_json_changes_nothing_but_the_strings_with_a_token(): void
    {
        $anon = Anonymizer::create();
        $anon->anonymize('DNI 12345678Z');

        $this->assertSame(
            '{ "id": 12345678901234567890, "n": 1.0, "o": {}, "l": [], "u": "a\/b \u00e1", "q": "12345678Z" }',
            $anon->restoreJson('{ "id": 12345678901234567890, "n": 1.0, "o": {}, "l": [], "u": "a\/b \u00e1", "q": "«DNI_1»" }'),
        );
    }

    public function test_restore_json_escapes_in_a_string_cut_before_its_end(): void
    {
        $anon = Anonymizer::create();
        $anon->anonymize("DNI 12345678\nZ");

        $this->assertSame('{"a":"12345678\nZ","b":"12345678\nZ y', $anon->restoreJson('{"a":"«DNI_1»","b":"«DNI_1» y'));
    }

    public function test_restore_json_leaves_the_text_around_the_json_alone(): void
    {
        $anon = Anonymizer::create();
        $anon->anonymize("Teléfono 600 123\n123");

        $this->assertSame(
            "Aquí va:\n```json\n{\"tel\":\"600 123\\n123\"}\n```",
            $anon->restoreJson("Aquí va:\n```json\n{\"tel\":\"«TEL_1»\"}\n```"),
        );
    }

    /**
     * @return array<string, array{0: string, 1: array<int, string>}>
     */
    public static function valuesHiddenByJsonEscapes(): array
    {
        return [
            'DNI that starts a line' => ["Datos:\n12345678Z", ['12345678Z']],
            'IBAN that starts a line' => ["Cuenta:\nES9121000418450200051332", ['ES9121000418450200051332']],
            'names that start a line' => ["Comparecen:\nJuan García López\nMaría Pérez Ruiz", ['Juan', 'García', 'López', 'María', 'Pérez', 'Ruiz']],
            'cells split by tabs' => ["Nombre\tJuan García López\tDNI\t12345678Z", ['Juan', 'García', 'López', '12345678Z']],
            'phone split by a line break' => ["Llame al 600 123\n123 por favor", ["600 123\n123"]],
            'case number with a slash' => ['Presentó los autos 123/2023 ayer', ['123/2023']],
            'accents' => ['El demandante José Núñez Ibáñez firma', ['José', 'Núñez', 'Ibáñez']],
            'email that starts a line' => ["Correo:\njuan@example.com", ['juan@example.com']],
        ];
    }

    /**
     * @param array<int, string> $personal
     */
    #[DataProvider('valuesHiddenByJsonEscapes')]
    public function test_anonymize_json_finds_what_the_escapes_hide(string $text, array $personal): void
    {
        foreach ([0, JSON_UNESCAPED_UNICODE, JSON_PRETTY_PRINT] as $flags) {
            $anon = Anonymizer::create();
            $json = json_encode(['items' => [['id' => 7, 'text' => $text]]], $flags);
            $sent = $anon->anonymizeJson([['role' => 'tool', 'content' => $json]], 'content')[0]['content'];

            $decoded = json_decode($sent, true);
            $this->assertSame(7, $decoded['items'][0]['id']);

            foreach ($personal as $value) {
                $this->assertStringNotContainsString($value, $decoded['items'][0]['text']);
                $this->assertContains($value, $anon->map()->entries());
            }

            $this->assertSame($text, json_decode($anon->restoreJson($sent), true)['items'][0]['text']);
        }
    }

    /**
     * @param array<int, string> $personal
     */
    #[DataProvider('valuesHiddenByJsonEscapes')]
    public function test_anonymize_and_restore_tell_json_by_themselves(string $text, array $personal): void
    {
        foreach ([0, JSON_UNESCAPED_UNICODE, JSON_PRETTY_PRINT] as $flags) {
            $json = json_encode(['items' => [['id' => 7, 'text' => $text]]], $flags);

            $anon = Anonymizer::create();
            $sent = $anon->anonymize($json);

            $this->assertSame(Anonymizer::create()->anonymizeJson($json), $sent);
            $this->assertSame($anon->restoreJson($sent), $anon->restore($sent));
            $this->assertSame(['items' => [['id' => 7, 'text' => $text]]], json_decode($anon->restore($sent), true));

            foreach ($personal as $value) {
                $this->assertStringNotContainsString($value, json_decode($sent, true)['items'][0]['text']);
            }

            // Outside a session too: a result, a stored scope, a plain map.
            $result = Laranon::anonymize($json);
            $this->assertSame($sent, $result->text);
            $this->assertSame($text, json_decode($result->restore($result->text), true)['items'][0]['text']);
            $this->assertSame($text, json_decode(Laranon::restore($result->text, $result->map->entries()), true)['items'][0]['text']);

            $scope = Laranon::scope('json-' . $flags);
            $this->assertSame($text, json_decode($scope->restore($scope->anonymize($json)->text), true)['items'][0]['text']);
        }
    }

    public function test_only_a_json_object_or_array_is_taken_for_json(): void
    {
        $anon = Anonymizer::create();

        $this->assertSame('["«TEL_1»"]', $anon->anonymize('[612345678]'));
        $this->assertSame('«TEL_1»', $anon->anonymize('612345678'));
        $this->assertSame('"«DNI_1»"', $anon->anonymize('"12345678Z"'));
        $this->assertSame('[nota] DNI «DNI_1»', $anon->anonymize('[nota] DNI 12345678Z'));

        // Text for a person keeps its line breaks as they are.
        $anon->anonymize("Teléfono 600 123\n123");
        $this->assertSame("Llame al 600 123\n123", $anon->restore('Llame al «TEL_2»'));
        $this->assertSame('{"tel":"600 123\n123"}', $anon->restore('{"tel":"«TEL_2»"}'));
    }

    public function test_a_stream_restores_text_and_never_json(): void
    {
        $anon = Anonymizer::create();
        $anon->anonymize("Teléfono 600 123\n123");

        // The chunk is a whole JSON array by chance.
        $stream = $anon->stream();
        $this->assertSame("[\"600 123\n123\"]", $stream->push('["«TEL_1»"]') . $stream->flush());
    }

    public function test_anonymize_json_shares_tokens_with_plain_text(): void
    {
        $anon = Anonymizer::create();
        $question = $anon->anonymize('¿Qué debe el demandante Juan García López?');
        $result = $anon->anonymizeJson(json_encode(['nota' => "Deudas:\nGarcía debe 100"]));

        $token = array_search('García', $anon->map()->entries(), true);

        $this->assertStringContainsString($token, $question);
        $this->assertSame(['nota' => "Deudas:\n{$token} debe 100"], json_decode($result, true));
    }

    public function test_anonymize_json_turns_a_number_with_personal_data_into_a_string(): void
    {
        $sent = Anonymizer::create()->anonymizeJson('{"telefono":612345678,"importe":1.50,"id":12345678901234567890}');

        $this->assertSame('{"telefono":"«TEL_1»","importe":1.50,"id":12345678901234567890}', $sent);
    }

    public function test_anonymize_json_never_runs_from_one_value_into_the_next(): void
    {
        $sent = Anonymizer::create()->anonymizeJson('{"url":"https://example.com/a","ok":"si","tels":["600123123","600123124"],"n":[600,123,125]}');

        $this->assertSame('{"url":"«URL_1»","ok":"si","tels":["«TEL_1»","«TEL_2»"],"n":[600,123,125]}', $sent);
    }

    public function test_anonymize_json_reads_json_inside_a_json_string(): void
    {
        $sent = Anonymizer::create()->anonymizeJson(json_encode(['body' => json_encode(['dni' => "DNI:\n12345678Z"])]));

        $this->assertSame(['dni' => "DNI:\n«DNI_1»"], json_decode(json_decode($sent, true)['body'], true));
    }

    public function test_anonymize_json_leaves_json_without_personal_data_byte_for_byte(): void
    {
        $json = '{ "id": 12345678901234567890, "n": 1.0, "o": {}, "l": [], "u": "a\/b \u00e1\n", "t": null }';

        $this->assertSame($json, Anonymizer::create()->anonymizeJson($json));
    }

    public function test_anonymize_json_keeps_the_json_valid_when_an_entity_holds_json_punctuation(): void
    {
        $anon = app('laranon')->withEntities(['Pepe","b":"Lola', 'Bar "El Rey" SL'])->newSession();
        $sent = json_decode($anon->anonymizeJson('{"a":"Pepe","b":"Lola","c":"Bar \"El Rey\" SL"}'), true);

        $this->assertIsArray($sent);
        $this->assertCount(3, $sent);
        $this->assertDoesNotMatchRegularExpression('/Pepe|Lola|Rey/', implode(' ', $sent));
    }

    public function test_anonymize_json_takes_text_that_is_not_json(): void
    {
        $anon = Anonymizer::create();

        $this->assertSame('', $anon->anonymizeJson(''));
        $this->assertSame('Tel. «TEL_1», DNI "«DNI_1»"', $anon->anonymizeJson('Tel. 600123123, DNI "12345678Z"'));
        $this->assertSame('{"dni":"«DNI_1»","nota":"corta', $anon->anonymizeJson('{"dni":"12345678Z","nota":"corta'));
    }
}
