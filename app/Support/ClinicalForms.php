<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

class ClinicalForms
{
    public const PHYSIO = [
        'illness' => 'Enfermedad actual',
        'personal_history' => 'Antecedentes personales y familiares',
        'surgery' => 'Antecedentes quirúrgicos',
        'medication' => 'Medicamentos',
        'allergies' => 'Alergias',
        'occupation' => 'Ocupación y actividad física',
        'pain_location' => 'Localización y características del dolor',
        'posture' => 'Evaluación postural',
        'mobility' => 'Movilidad articular',
        'goniometry' => 'Goniometría (°)',
        'strength' => 'Fuerza muscular',
        'functional_tests' => 'Pruebas funcionales',
        'frequency' => 'Frecuencia de atención',
        'comparison' => 'Resultados de reevaluación o alta',
    ];

    public function official(string $kind): array
    {
        $keys = match ($kind) {
            'progress' => ['pain_location', 'mobility', 'strength', 'functional_tests'],
            'review' => ['pain_location', 'goniometry', 'strength', 'functional_tests', 'comparison'],
            'discharge' => ['comparison', 'functional_tests'],
            default => array_keys(self::PHYSIO),
        };

        return array_map(fn (string $key) => ['key' => $key, 'label' => self::PHYSIO[$key], 'type' => 'text', 'required' => false], $keys);
    }

    public function answers(array $schema, array $input, bool $final): array
    {
        $answers = [];
        foreach ($schema as $field) {
            $value = $input[$field['key']] ?? null;
            if ($value !== null && (! is_string($value) || mb_strlen($value) > 5000
                || ($field['type'] === 'number' && ! is_numeric($value))
                || ($field['type'] === 'yes_no' && ! in_array($value, ['yes', 'no'], true)))) {
                throw ValidationException::withMessages(['answers.'.$field['key'] => 'Revisa la respuesta de '.$field['label'].'.']);
            }
            if ($final && $field['required'] && ($value === null || trim($value) === '')) {
                throw ValidationException::withMessages(['answers.'.$field['key'] => 'Completa el campo '.$field['label'].'.']);
            }
            if ($value !== null) {
                $answers[$field['key']] = $value;
            }
        }

        return $answers;
    }
}
