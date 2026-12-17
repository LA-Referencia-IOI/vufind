<?php
// Run with PHP CLI in isolation. No application bootstrap or external services.
namespace VuFind\RecordDriver {
    class SolrDefault
    {
        public function __construct(protected array $fields)
        {
        }
    }
}

namespace {
    use LAReferencia\RecordDriver\LAReferenciaSolrDefault as Driver;

    require dirname(__DIR__) . '/src/LAReferencia/RecordDriver/LAReferenciaSolrDefault.php';

    function checkSame(mixed $actual, mixed $expected): void
    {
        if ($actual !== $expected) {
            throw new RuntimeException(var_export([$actual, $expected], true));
        }
    }

    $record = new Driver([
        'author_facet' => ['Author', 'Author'],
        'description' => ['Submitted by repository', '<p>Abstract</p>'],
        'url' => ['javascript:void(0)', 'https://doi.org/10.1234/example'],
        'prd_ford_area_str_mv' => ['3'],
        'enr_ford_area_str_mv' => ['1'],
        'prd_ford_field_str_mv' => ['1.6'],
        'prd_ford_area_prob_f' => 0.6784,
        'prd_ford_field_prob_f' => 0.4305,
        'prd_ford_area_adv_f' => 0,
        'enr_license_l1_str_mv' => ['CC_BY', 'CC_BY'],
    ]);
    $bib = $record->getLrBibliography();
    checkSame($bib['authors'], ['Author']);
    checkSame($bib['summary'], 'Abstract');
    checkSame(array_values($bib['links']), ['https://doi.org/10.1234/example']);
    checkSame(isset($record->getLrEnrichments()['field']), false);
    $values = $record->getLrEnrichments(true);
    checkSame($values['area']['code'], '3');
    checkSame($values['field']['code'], '1.6');
    checkSame($values['area']['scores']['adv'], 0.0);
    checkSame($values['license_l1'], ['CC_BY']);
    checkSame((new Driver(['enr_ford_area_str_mv' => ['1']]))->getLrEnrichments(), []);
    $goals = new Driver([
        'prd_ods_str_mv' => ['ODS-16', 'ODS-04', 'ODS-01', 'ODS-02', 'ODS-03', 'ODS-18'],
        'prd_ods_prob_str_mv' => [
            'ODS-04|0.81149', 'ODS-16|0.38052', 'ODS-01|0', 'ODS-02|1.2', 'ODS-02|bad',
            'ODS-03|0.4', 'ODS-03|0.5', 'ODS-17|0.9', '0.95',
        ],
    ]);
    checkSame($goals->getLrEnrichments()['ods'], [
        'ODS-01' => 0.0, 'ODS-02' => null, 'ODS-03' => null, 'ODS-04' => 0.81149, 'ODS-16' => 0.38052,
    ]);
    $legacy = new Driver(['prd_ods_str_mv' => ['ODS-04']]);
    checkSame($legacy->getLrEnrichments()['ods'], ['ODS-04' => null]);
    $multi = new Driver([
        'description' => ["Submitted by repository\n\nLong abstract\n\nShort", 'Short'],
        'summary' => ['Ignored fallback'],
    ]);
    checkSame($multi->getLrBibliography()['summary'], "Long abstract\n\nShort");
    $fallback = new Driver(['description' => ['Tribunal: committee'], 'summary' => ['Fallback']]);
    checkSame($fallback->getLrBibliography()['summary'], 'Fallback');
    $limits = Driver::lrThresholds(0.9, 0.1);
    checkSame($limits, [0.3, 0.6]);
    checkSame(Driver::lrLevel(0.3, $limits), 'medium');
    checkSame(Driver::lrLevel(0.6, $limits), 'medium');
    checkSame(Driver::lrLevel(0.6001, $limits), 'high');
    checkSame(Driver::lrLevel(0.0, $limits), 'low');
    checkSame(Driver::lrLevel(null, $limits), null);
    checkSame(Driver::lrLevel(1.1, $limits), null);
    echo "Record data checks passed\n";
}
