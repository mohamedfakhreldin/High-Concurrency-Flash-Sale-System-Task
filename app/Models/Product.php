<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use HasFactory;

    protected $guarded = [];



    /**
     * Relationship to the Holds for this product.
     */
    public function holds()
    {
        return $this->hasMany(Hold::class);
    }

    /**
     * Relationship to the Orders for this product.
     */
    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}