<?php

namespace Razorpay\Api;

use Countable;
use Razorpay\Api\Errors;

class Collection extends Entity implements Countable
{
    public function count():int
    {
        $count = 0;

        if (isset($this->attributes['count']))
        {
            $value = $this->attributes['count'];
            if (!is_int($value) && !is_numeric($value))
            {
                throw new Errors\BadRequestError(
                    'Count must be an integer.',
                    Errors\ErrorCode::BAD_REQUEST_ERROR,
                    400);
            }
            return (int)$value;
        }

        return $count;
    }
}
