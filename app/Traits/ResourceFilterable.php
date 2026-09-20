<?php

namespace App\Traits;

use Illuminate\Http\Resources\MissingValue;

trait ResourceFilterable
{
    /**
     * Filter null inputs.
     */
    protected function fields(): array
    {
        return collect($this->prepareResponse())
            ->only(array_merge(array_keys($this->resource->getAttributes()), $this->resource->getAppends()))
            ->toArray();
    }

    protected function prepareResponse(): array
    {
        $data = [];
        $class = $this->model;
        $classObj = new $class;
        $fields = array_merge($classObj->getQueryFields(), $classObj->getAppends());
        $hiddenFields = $classObj->getHidden();
        $casts = $classObj->getCasts();
        foreach ($fields as $field) {
            if (! in_array($field, $hiddenFields)) {
                if (isset($casts[$field])) {
                    /*
                     * `immutable_*` MUST be listed here.
                     *
                     * Every model moved from `datetime` to `immutable_datetime`
                     * when the epoch-int cast bug was fixed, and this switch
                     * was not updated with them. The result was silent: no
                     * error, just every date in every resource using this trait
                     * falling through to `default` and serialising as ISO-8601
                     * instead of the `d-m-Y H:i:s` the product displays.
                     */
                    switch ($casts[$field]) {
                        case 'datetime':
                        case 'immutable_datetime':
                            $data[$field] = optional($this->$field)->format('d-m-Y H:i:s');
                            break;
                        case 'date':
                        case 'immutable_date':
                            $data[$field] = optional($this->$field)->format('d-m-Y');
                            break;
                        default: // Used for id
                            $data[$field] = $this->$field;
                    }
                } else {
                    $data[$field] = $this->$field;
                }
            }
        }

        return $data;
    }

    protected function whenLoadedMedia(string $key, bool $isResource = false)
    {
        if (! method_exists($this->resource, 'getMedia')) { // @phpstan-ignore function.alreadyNarrowedType
            return new MissingValue;
        }

        $mediaInput = request()->input('media');
        if (! empty($mediaInput)) {
            $mediaInput = explode(',', $mediaInput);
            if (in_array($key, $mediaInput)) {
                if ($isResource) {
                    return $this->resource->getMedia($key)->first();
                }

                return $this->resource->getMedia($key);
            } else {
                return new MissingValue;
            }
        } else {
            return new MissingValue;
        }
    }
}
