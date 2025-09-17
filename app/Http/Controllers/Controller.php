<?php

namespace App\Http\Controllers;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use OpenApi\Attributes as OA;
#[
    OA\Info(
        version: "1.0.0",
        title: "Attendance Documentation",
        description: "API Documentation for Klizo's Attendance System"
    ),
    OA\Server(
        url: 'http://127.0.0.1:8000/',
        description: 'Local server'
    ),
    OA\Server(
        url: 'https://dev.new.attendance.klizos.com/',
        description: 'Dev server'
    ),
    OA\Server(
        url: 'https://attendance.klizos.com/',
        description: 'Production server'
    ),
    OA\SecurityScheme(
        securityScheme: 'bearerAuth',
        type: "http",
        name: "Authorization",
        in: "header",
        scheme: "bearer"
    )
]

abstract class Controller
{
    use AuthorizesRequests, ValidatesRequests;

   
   public function successResponse($data = null, $message = 'Success', $statusCode = 200)
    {
        return response()->json([
            'statusCode' => $statusCode,
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $statusCode);
    }

    public function errorResponse($message = 'Something went wrong', $statusCode = 500, $errors = [])
    {
        return response()->json([
            'statusCode' => $statusCode,
            'success' => false,
            'message' => $message,
            'data' => null,
            'errors' => $errors,
        ], (int) $statusCode);
    }
}
