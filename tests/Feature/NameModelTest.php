<?php

namespace EduLazaro\Laranon\Tests\Feature;

use EduLazaro\Laranon\Anonymizer;
use EduLazaro\Laranon\Contracts\NameReader;
use EduLazaro\Laranon\Integrations\ScrubLogsProcessor;
use EduLazaro\Laranon\Laranon;
use EduLazaro\Laranon\NameModel\ModelFiles;
use EduLazaro\Laranon\Strategies\TokenStrategy;
use EduLazaro\Laranon\Tests\Fakes\FakeNameReader;
use EduLazaro\Laranon\Tests\TestCase;
use EduLazaro\Laranon\Vault\ArrayVaultStore;
use InvalidArgumentException;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class NameModelTest extends TestCase
{
    /**
     * An anonymizer whose model says this of each word, and 0 of the rest.
     *
     * @param array<string, float> $probabilities
     */
    protected function reading(array $probabilities): Anonymizer
    {
        $this->app->forgetInstance(Anonymizer::class);
        $this->app->instance(NameReader::class, new FakeNameReader($probabilities));

        return $this->app->make(Anonymizer::class)->nameModel();
    }

    protected function reader(): FakeNameReader
    {
        return $this->app->make(NameReader::class);
    }

    public function test_the_model_is_used_only_where_the_code_asks_for_it(): void
    {
        $anonymizer = $this->reading(['Xzqwy' => 1.0]);

        $this->assertSame('Xzqwy firmó.', $this->app->make('laranon')->anonymize('Xzqwy firmó.')->text);
        $this->assertSame('Xzqwy firmó.', $anonymizer->nameModel(false)->anonymize('Xzqwy firmó.')->text);
        $this->assertSame([], $this->reader()->texts);

        $this->assertSame('«AP_1» firmó.', $anonymizer->anonymize('Xzqwy firmó.')->text);
        $this->assertSame('«AP_1» firmó.', Laranon::nameModel()->newSession()->anonymize('Xzqwy firmó.'));
        $this->assertSame('Xzqwy firmó.', $this->app->make('laranon')->anonymize('Xzqwy firmó.')->text);
    }

    public function test_a_word_of_the_lists_is_left_when_the_model_does_not_see_a_name(): void
    {
        $text = 'Lo acordó Francisco Consejo ante Marta.';

        $this->assertStringNotContainsString('Consejo', $this->reading([])->nameModel(false)->anonymize($text)->text);
        $this->assertSame('Lo acordó «PER_M_1» Consejo ante Marta.', $this->reading(['Francisco' => 0.9, 'Marta' => 0.1])->anonymize($text)->text);
    }

    public function test_a_name_nobody_knows_is_hidden_only_when_the_model_is_sure(): void
    {
        $this->assertSame('Habló con Xzqwy.', $this->reading(['Xzqwy' => 0.97])->anonymize('Habló con Xzqwy.')->text);
        $this->assertSame('Habló con «AP_1».', $this->reading(['Xzqwy' => 0.98])->anonymize('Habló con Xzqwy.')->text);
    }

    public function test_a_plausible_word_is_hidden_beside_a_sure_one(): void
    {
        $result = $this->reading(['Xzqwy' => 0.99, 'Bzkrt' => 0.4, 'Wqtzy' => 0.4])->anonymize('Habló Xzqwy Bzkrt con Wqtzy.');

        $this->assertSame('Habló «PER_1» «AP_1» con Wqtzy.', $result->text);
    }

    #[DataProvider('namesTheModelMisses')]
    public function test_a_word_that_is_only_a_name_is_hidden_although_the_model_misses_it(string $text, string $expected): void
    {
        $session = $this->reading([])->newSession();

        $this->assertSame($expected, $session->anonymize($text));
        $this->assertSame($text, $session->restore($expected));
    }

    public static function namesTheModelMisses(): array
    {
        return [
            'full name' => ['Compareció Ainhoa Zubizarreta y firmó.', 'Compareció «PER_F_1» «AP_1» y firmó.'],
            'after an honorific' => ['El recurso del Sr. Zubizarreta se desestima.', 'El recurso del Sr. «AP_1» se desestima.'],
            'in capitals' => ['COMPARECE AINHOA ZUBIZARRETA Y FIRMA', 'COMPARECE «PER_F_1» «AP_1» Y FIRMA'],
            'Catalan' => ['Va comparèixer Meritxell Cerqueda i va signar.', 'Va comparèixer «PER_F_1» «AP_1» i va signar.'],
            'the surname alone, later' => ['Compareció Ainhoa Zubizarreta. El juez citó a Zubizarreta.', 'Compareció «PER_F_1» «AP_1». El juez citó a «AP_1».'],
            'the numeral stays' => ['Reinó Ainhoa Etxeberria III.', 'Reinó «PER_F_1» «AP_1» III.'],
            'an ordinary word stays' => ['Lo acordó Ainhoa Consejo.', 'Lo acordó «PER_F_1» Consejo.'],
        ];
    }

    #[DataProvider('wordsTheModelDecides')]
    public function test_the_model_decides_on_the_rest_of_the_words_of_the_lists(string $text): void
    {
        $this->assertNotSame($text, $this->reading([])->nameModel(false)->anonymize($text)->text);
        $this->assertSame($text, $this->reading([])->anonymize($text)->text);
    }

    public static function wordsTheModelDecides(): array
    {
        return [
            'an ordinary word after an honorific' => ['El recurso del Sr. Campo se desestima.'],
            'an article' => ['Las Cortes de Castilla-La Mancha han aprobado y yo, en nombre del Rey, promulgo la siguiente Ley.'],
            'a language with no list of ordinary words' => ['Die Klage von Anna Schneider wurde vom Gericht abgewiesen.'],
        ];
    }

    #[DataProvider('ordinaryWords')]
    public function test_ordinary_words_are_not_a_name_by_themselves(string $text, string $expected): void
    {
        $sure = ['Consejo' => 1.0, 'Rector' => 1.0, 'Campo' => 1.0, 'Rosa' => 1.0];

        $this->assertSame($expected, $this->reading($sure)->anonymize($text)->text);
    }

    public static function ordinaryWords(): array
    {
        return [
            ['Lo decide el Consejo Rector.', 'Lo decide el Consejo Rector.'],
            ['Lo firmó el Sr. Campo.', 'Lo firmó el Sr. «AP_1».'],
            ['Lo firmó Rosa Campo.', 'Lo firmó «PER_F_1» «AP_1».'],
        ];
    }

    #[DataProvider('knownSurnames')]
    public function test_a_surname_already_seen_is_hidden_unless_it_is_used_as_a_word(string $text, string $expected): void
    {
        $session = $this->reading(['Juan' => 0.99, 'Campo' => 0.99, 'Etxeberria' => 0.99, 'Cruz' => 0.99])->newSession();
        $this->assertSame('Es «PER_M_1» «AP_1» «AP_2» «AP_3».', $session->anonymize('Es Juan Campo Cruz Etxeberria.'));

        // From here on the model sees no name anywhere.
        $this->reader()->probabilities = [];

        $this->assertSame($expected, $session->anonymize($text));
        $this->assertSame($text, $session->restore($expected));
    }

    public static function knownSurnames(): array
    {
        return [
            ['Asunto Campo', 'Asunto «AP_1»'],
            ['¿Qué pasa con Campo?', '¿Qué pasa con «AP_1»?'],
            ['CAMPO NO CONTESTA', '«AP_1» NO CONTESTA'],
            ['Asunto Campo Cruz', 'Asunto «AP_1» «AP_2»'],
            ['Asunto Etxeberria', 'Asunto «AP_3»'],
            ['La finca está en el Campo de Gibraltar.', 'La finca está en el Campo de Gibraltar.'],
            ['Campo de Gibraltar', 'Campo de Gibraltar'],
            ['Vive en Santa Cruz.', 'Vive en Santa Cruz.'],
            ['Un donativo a Cruz Roja.', 'Un donativo a Cruz Roja.'],
            ['Trabaja en el campo.', 'Trabaja en el campo.'],
        ];
    }

    public function test_titles_particles_and_numerals_stay_in_cleartext(): void
    {
        $anonymizer = $this->reading(['Doña' => 1.0, 'Xzqwy' => 1.0, 'de' => 1.0, 'Bzkrt' => 1.0, 'VI' => 1.0]);

        $this->assertSame(
            'Doña «PER_1» de «AP_1» VI firmó el Título VI.',
            $anonymizer->anonymize('Doña Xzqwy de Bzkrt VI firmó el Título VI.')->text,
        );
    }

    public function test_tokens_and_identifiers_are_not_names(): void
    {
        $text = '«PER_1» subió contrato_Xzqwy.pdf y FORM_XZQWY.';

        $this->assertSame($text, $this->reading(['PER' => 1.0, 'Xzqwy' => 1.0, 'XZQWY' => 1.0])->anonymize($text)->text);
    }

    public function test_the_first_word_is_a_surname_when_it_is_not_a_given_name(): void
    {
        $anonymizer = $this->reading(['García' => 1.0, 'López' => 1.0, 'Juan' => 1.0]);

        $this->assertSame('«AP_1» «AP_2» aceptó.', $anonymizer->anonymize('García López aceptó.')->text);
        $this->assertSame('«AP_1» «AP_2» aceptó.', $anonymizer->except('person')->anonymize('García López aceptó.')->text);
        $this->assertSame('Juan «AP_1» aceptó.', $anonymizer->except('person')->anonymize('Juan García aceptó.')->text);
    }

    public function test_a_hyphenated_surname_has_one_token(): void
    {
        $this->assertSame(
            'Habló con «PER_1» «AP_1».',
            $this->reading(['Xzqwy' => 1.0, 'Bzkrt' => 1.0, 'Wqtzy' => 1.0])->anonymize('Habló con Xzqwy Bzkrt-Wqtzy.')->text,
        );
    }

    public function test_a_name_in_capitals_is_read_as_ordinary_text(): void
    {
        $anonymizer = $this->reading(['Juan' => 0.99, 'García' => 0.99, 'López' => 0.99]);

        $this->assertSame('EL DEMANDANTE «PER_M_1» «AP_1».', $anonymizer->anonymize('EL DEMANDANTE JUAN GARCÍA.')->text);
        $this->assertSame(['El', 'demandante', 'Juan', 'García', '.'], $this->reader()->texts[0]);
        $this->assertSame('«AP_1» «AP_2», «PER_M_1»', $anonymizer->anonymize('GARCÍA LÓPEZ, JUAN')->text);
    }

    public function test_the_rest_of_the_personal_data_does_not_depend_on_the_model(): void
    {
        $anonymizer = $this->reading([]);

        $this->assertSame(
            '«DNI_1», «EMAIL_1»',
            $anonymizer->anonymize('12345678Z, maria@example.com')->text,
        );
        $this->assertSame(
            'Firma «CLIENT_1».',
            $anonymizer->withEntities([['value' => 'Consejo Rey', 'type' => 'client']])->anonymize('Firma Consejo Rey.')->text,
        );
    }

    public function test_a_text_is_read_once(): void
    {
        $session = $this->reading(['Xzqwy' => 1.0])->newSession();

        foreach (range(1, 3) as $ignored) {
            $this->assertSame('Firma «AP_1».', $session->anonymize('Firma Xzqwy.'));
        }

        $session->anonymize('sin una sola mayúscula');

        $this->assertCount(1, $this->reader()->texts);
    }

    public function test_the_model_is_not_loaded_when_names_are_not_asked_for(): void
    {
        $this->reading([])->only('dni')->anonymize('Juan García, 12345678Z');
        $this->reading([])->except(['person', 'surname'])->anonymize('Juan García, 12345678Z');

        $this->assertSame([], $this->reader()->texts);
    }

    public function test_log_lines_are_scrubbed_without_the_model(): void
    {
        $this->reading([]);

        $record = (new ScrubLogsProcessor())(new LogRecord(new \DateTimeImmutable(), 'app', Level::Info, 'Alta de Juan García'));

        $this->assertStringNotContainsString('García', $record->message);
        $this->assertSame([], $this->reader()->texts);
    }

    public function test_a_missing_model_is_an_error_and_not_a_text_in_cleartext(): void
    {
        $this->app->forgetInstance(Anonymizer::class);
        $this->app->bind(ModelFiles::class, fn () => new ModelFiles(sys_get_temp_dir() . '/laranon-nothing-here'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/laranon:install-model|FFI/');

        $this->app->make(Anonymizer::class)->nameModel()->anonymize('Firma Juan García.');
    }

    public function test_an_anonymizer_built_by_hand_without_a_model_says_so(): void
    {
        $anonymizer = new Anonymizer([], ['token' => new TokenStrategy()], 'token', new ArrayVaultStore());

        $this->assertSame('Hola', $anonymizer->nameModel(false)->anonymize('Hola')->text);

        $this->expectException(InvalidArgumentException::class);
        $anonymizer->nameModel();
    }
}
