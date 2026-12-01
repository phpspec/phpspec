<?php

namespace spec\PhpSpec\Exception\Example;

use PhpSpec\ObjectBehavior;

class ErrorExceptionSpec extends ObjectBehavior
{
    function it_is_an_example_exception()
    {
        $this->beConstructedWith(E_USER_WARNING, 'Nope!', 'src/Foo.php', 9);

        $this->shouldBeAnInstanceOf('PhpSpec\Exception\Example\ExampleException');
    }

    function it_names_the_level_of_a_known_error()
    {
        $this->beConstructedWith(E_USER_WARNING, 'Nope!', 'src/Foo.php', 9);

        $this->getMessage()->shouldReturn('warning: Nope! in src/Foo.php line 9');
    }

    function it_shows_the_number_of_a_level_it_has_no_name_for()
    {
        $this->beConstructedWith(E_DEPRECATED, 'Old!', 'src/Foo.php', 9);

        $this->getMessage()->shouldReturn('8192: Old! in src/Foo.php line 9');
    }
}
