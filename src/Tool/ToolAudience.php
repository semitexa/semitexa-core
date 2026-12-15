<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * Who a tool or an app is for: a site's staff only (the default), or its
 * members too, the signed-in people who are not on its staff.
 *
 * A surface that serves members offers them only what says Members; anything
 * that says nothing is staff's, so a tool added without a word is never handed
 * to a stranger. `operatorOnly` stays the narrower rule above both.
 */
enum ToolAudience: string
{
    case Staff = 'staff';
    case Members = 'members';

    /**
     * The audience a class declares with #[AsTool] or #[AsApp]; Staff when it
     * declares none, carries neither, or cannot be read.
     */
    public static function of(string $class): self
    {
        try {
            // Loading is inside the guard too: a class whose parent cannot be
            // loaded throws from class_exists() itself.
            if (!class_exists($class)) {
                return self::Staff;
            }
            $ref = new \ReflectionClass($class);
            $attributes = [...$ref->getAttributes(AsTool::class), ...$ref->getAttributes(AsApp::class)];
            if ($attributes === []) {
                return self::Staff;
            }
            // Members only when every declaration says so: one that says staff,
            // or that cannot be read, keeps the class with the staff.
            foreach ($attributes as $attribute) {
                if ($attribute->newInstance()->audience !== self::Members) {
                    return self::Staff;
                }
            }
        } catch (\Throwable) {
            return self::Staff;
        }

        return self::Members;
    }
}
