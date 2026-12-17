<?php


namespace Pressmind\ORM\Object\Itinerary\Step;


use \Exception;
use Pressmind\Image\Downloader;
use Pressmind\Image\Processor\Adapter\WebPicture;
use Pressmind\Image\Processor\Config;
use Pressmind\ORM\Object\AbstractObject;
use Pressmind\ORM\Object\Itinerary\Variant\Step\DocumentMediaObject\Derivative;
use Pressmind\Registry;

/**
 * Class DocumentMediaObject
 * @package Pressmind\ORM\Object\Itinerary\Variant\Step
 * @property integer $id
 * @property integer $id_step
 * @property integer $id_media_object
 * @property integer $id_object_type
 * @property string $var_name
 * @property string|null $label
 * @property string $name
 */
class TextMediaObject extends AbstractObject
{
    protected function parsePropertyValue($name, $value, $direction = 'input')
    {
        // Webcore uses an empty label for an unannotated link. "0" is also valid text.
        if ($name === 'label' && is_string($value)) {
            return $value;
        }
        return parent::parsePropertyValue($name, $value, $direction);
    }

    protected $_definitions = [
        'class' => [
            'name' => self::class
        ],
        'database' => [
            'table_name' => 'pmt2core_itinerary_step_text_media_objects',
            'primary_key' => 'id'
        ],
        'properties' => [
            'id' => [
                'title' => 'id',
                'name' => 'id',
                'type' => 'integer',
                'required' => true,
                'validators' => null,
                'filters' => null
            ],
            'id_step' => [
                'title' => 'id_step',
                'name' => 'id_step',
                'type' => 'integer',
                'required' => false,
                'validators' => [
                    [
                        'name' => 'maxlength',
                        'params' => 22,
                    ],
                    [
                        'name' => 'unsigned',
                        'params' => null,
                    ]
                ],
                'index' => [
                    'id_step' => 'index'
                ],
                'filters' => null
            ],
            'id_media_object' => [
                'title' => 'id_media_object',
                'name' => 'id_media_object',
                'type' => 'integer',
                'required' => false,
                'validators' => [
                    [
                        'name' => 'maxlength',
                        'params' => 22,
                    ],
                    [
                        'name' => 'unsigned',
                        'params' => null,
                    ]
                ],
                'index' => [
                    'id_media_object' => 'index'
                ],
                'filters' => null
            ],
            'id_object_type' => [
                'title' => 'id_object_type',
                'name' => 'id_object_type',
                'type' => 'integer',
                'required' => false,
                'validators' => [
                    [
                        'name' => 'maxlength',
                        'params' => 22,
                    ],
                    [
                        'name' => 'unsigned',
                        'params' => null,
                    ]
                ],
                'index' => [
                    'id_object_type' => 'index'
                ],
                'filters' => null
            ],
            'var_name' => [
                'title' => 'var_name',
                'name' => 'var_name',
                'type' => 'string',
                'required' => false,
                'validators' => [
                    [
                        'name' => 'maxlength',
                        'params' => 255,
                    ]
                ],
                'filters' => null
            ],
            'label' => [
                'title' => 'label',
                'name' => 'label',
                'type' => 'string',
                'required' => false,
                'validators' => null,
                'filters' => null
            ],
            'name' => [
                'title' => 'name',
                'name' => 'name',
                'type' => 'string',
                'required' => false,
                'validators' => null,
                'filters' => null
            ],
        ]
    ];
}
