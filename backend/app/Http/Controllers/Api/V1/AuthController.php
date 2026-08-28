<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService)
    {
    }

    /**
     * Register a new user.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->authService->register($request->validated());

        return response()->json([
            'message' => 'User registered successfully.',
            'data' => [
                'user'  => new UserResource($result['user']),
                'token' => $result['token'],
            ],
        ], 201);
    }

    /**
     * Authenticate the user.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $request->ensureIsNotRateLimited();

        try {
            $result = $this->authService->login($request->validated());
        } catch (ValidationException $e) {
            // Only wrong guesses count towards the limit — see LoginRequest.
            $request->recordFailedAttempt();

            throw $e;
        }

        $request->clearAttempts();

        return response()->json([
            'message' => 'User logged in successfully.',
            'data' => [
                'user' => new UserResource($result['user']),
                'token' => $result['token'],
            ],
        ], 200);
    }

    /**
     * The currently authenticated user.
     *
     * Lets a client re-read its own account without caching it forever — a
     * suspension, a new verified badge or an edited profile all land here.
     */
    public function user(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'User retrieved successfully.',
            'data' => new UserResource($request->user()),
        ], 200);
    }

    /**
     * Logout the user (revoke token).
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'User logged out successfully.',
            'data' => (object) [],
        ], 200);
    }
}
