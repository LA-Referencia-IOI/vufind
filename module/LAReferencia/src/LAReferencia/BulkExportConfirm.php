<?php

namespace LAReferencia;

use Laminas\Captcha\AdapterInterface as CaptchaAdapter;
use Laminas\Form\Element;
use Laminas\Form\Form;
use Laminas\InputFilter\Input;
use Laminas\InputFilter\InputFilter;

class BulkExportConfirm extends Form
{
    protected $captcha;

    public function __construct(CaptchaAdapter $captcha, bool $emailRequired = true)
    {
        parent::__construct();

        $this->captcha = $captcha;

        $this->add([
            'type' => Element\Select::class,
            'attributes' => [
                'multiple' => 'multiple',
            ],
            'name' => 'fields',
            'options' => [
                'disable_inarray_validator' => true,
            ],
        ]);

        $this->add([
            'type' => Element\Select::class,
            'name' => 'os',
            'options' => [
                'value_options' => [
                    '0' => 'Windows',
                    '1' => 'Linux',
                    '2' => 'Mac OS',
                ],
            ],
        ]);

        $email = new Element\Email('email');
        $email->setAttribute('required', $emailRequired);
        $this->add($email);

        $this->add([
            'type' => Element\Captcha::class,
            'name' => 'captcha',
            'options' => [
                'captcha' => $this->captcha,
            ],
        ]);

        $this->add([
            'name' => 'send',
            'type' => 'Submit',
            'attributes' => [
                'class' => 'btn btn-primary',
            ],
        ]);

        $fieldsInput = [
            'name' => 'fields',
            'required' => false,
        ];

        $osInput = [
            'name' => 'os',
            'required' => false,
        ];

        $emailInput = $email->getInputSpecification();
        $emailInput['required'] = $emailRequired;

        $captchaInput = new Input('captcha');
        $sendInput = new Input('send');

        $inputFilter = new InputFilter();
        $inputFilter->add($fieldsInput);
        $inputFilter->add($osInput);
        $inputFilter->add($emailInput);
        $inputFilter->add($captchaInput);
        $inputFilter->add($sendInput);

        $this->setInputFilter($inputFilter);
    }
}
