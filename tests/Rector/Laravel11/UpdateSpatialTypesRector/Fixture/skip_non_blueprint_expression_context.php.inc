<?php

namespace App\Fixtures\Laravel11\UpdateSpatialTypesRector;

final class OtherSpatialObject
{
    public function point(string $column): string
    {
        return $column;
    }
}

$object = new OtherSpatialObject;
$assigned = $object->point('coordinates');
return $object->point('return_coordinates');

?>
