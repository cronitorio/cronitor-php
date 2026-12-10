<?php

// AspectMock (the test double library, pinned to an unreleased commit) calls spl_object_hash() on every
// call into a woven class, and PHP 8.6 deprecates that function. An unqualified call inside a namespace
// uses the namespace's own function when there is one, so this stand-in keeps thousands of deprecation
// notices of the test tooling out of the SDK's error handler, where the tests would see them as breadcrumbs.

namespace AspectMock\Core;

if (!function_exists(__NAMESPACE__ . '\spl_object_hash')) {
    function spl_object_hash($object)
    {
        return sprintf('%032x', \spl_object_id($object));
    }
}
