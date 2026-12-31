<?php
require_once _XE_PATH_.'classes/context/Context.class.php';
require_once _XE_PATH_.'classes/display/HTMLDisplayHandler.php';

class HTMLDisplayHandlerTest extends \Codeception\TestCase\Test
{
    public function testPreserveTextAreaValue()
    {
        $handler = new HTMLDisplayHandler();
        $expected = array(
            'a < b & c' => 'a &lt; b &amp; c',
            '<p>a &lt; b</p>' => '&lt;p&gt;a &lt; b&lt;/p&gt;',
            '</textarea><b>c</b>' => '&lt;/textarea&gt;&lt;b&gt;c&lt;/b&gt;',
        );
        foreach($expected as $value => $text)
        {
            Context::set('INPUT_ERROR', array('content' => $value));
            $html = $handler->_preserveTextAreaValue(array('<textarea name="content">old</textarea>', 'content'));
            $this->assertSame('<textarea name="content">' . $text . '</textarea>', $html);
        }
        Context::set('INPUT_ERROR', null);
    }
}
