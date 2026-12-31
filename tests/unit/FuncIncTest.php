<?php
require_once( _XE_PATH_.'config/func.inc.php');

class FuncIncTest extends \Codeception\TestCase\Test
{
    static public function provider()
    {
        return array(
            // remove iframe
            array(
                '<div class="frame"><iframe src="path/to/file.html"></iframe><p><a href="#iframe">IFrame</a></p></div>',
                // '<div class="frame">&lt;iframe src="path/to/file.html">&lt;/iframe><p><a href="#iframe">IFrame</a></p></div>'
                '<div class="frame"><iframe></iframe><p><a href="#iframe">IFrame</a></p></div>'
            ),
            // expression
            array(
                '<div class="dummy" style="xss:expr/*XSS*/ession(alert(\'XSS\'))">',
                '<div class="dummy"></div>'
            ),
            // no quotes and no semicolon - http://ha.ckers.org/xss.html
            array(
                '<img src=javascript:alert(\'xss\')>',
                ''
            ),
            // embedded encoded tab to break up XSS - http://ha.ckers.org/xss.html
            array(
                '<IMG SRC="jav&#x09;ascript:alert(\'XSS\');">',
                ''
            ),
            // issue 178
            array(
                '<img src="invalid.jpg"\nonerror="alert(1)" />',
                '<img src="invalid.jpg" alt="invalid.jpg" />'
            ),
            // issue 534
            array(
                '<img src=\'as"df dummy=\'"1234\'" 4321\' asdf/*/>*/"  onerror="console.log(\'Yet another XSS\')">',
                '<img src="as" alt="as&quot;df dummy=" />*/"  onerror="console.log(\'Yet another XSS\')"&gt;'
            ),
            // issue 602
            array(
                '<img alt="test" src="(http://hack.domain.com/www/u/2010/0611/nmms_215646753.gif" onload="eval(String.fromCharCode(105,61,49,48,48,59,119,104,105,108,101, 40,105,62,48,41,97,108,101,114,116,40,40,105,45,45,41,43,39,48264,47564,32, 45908,32,53364,47533,54616,49464,50836,39,41,59));">',
                ''
            ),
            // issue #1813 https://github.com/xpressengine/xe-core/issues/1813
            array(
                '<img src="?act=dispLayoutPreview" alt="dummy" />',
                '<img alt="dummy" />'
            ),
            array(
                '<img src="?act =dispLayoutPreview" alt="dummy" />',
                '<img alt="dummy" />'
            ),
            array(
                "<img src=\"?act\n=dispLayoutPreview\" alt=\"dummy\" />",
                '<img alt="dummy" />'
            ),
            array(
                "<img src=\"?pam=act&a\nct  =\r\n\tdispLayoutPreview\" alt=\"dummy\" />",
                '<img alt="dummy" />'
            ),
            // an entity written as text stays text
            array(
                '<img src="a.jpg" alt="&amp;#62;&amp;#60;img src=\'b.jpg\' editor_component=\'image_link\'&amp;#62;" />',
                '<img src="a.jpg" alt="&amp;#62;&amp;#60;img src=\'b.jpg\' editor_component=\'image_link\'&amp;#62;" />'
            ),
            array(
                '<a href="&amp;#X6A;avascript:alert(1)">a</a>',
                '<a href="&amp;#X6A;avascript:alert(1)">a</a>'
            ),
            array(
                '<p title="A &amp; B">&amp;lt;b&amp;gt; &lt;b&gt; &amp;nbsp;</p>',
                '<p title="A &amp; B">&amp;lt;b&amp;gt; &lt;b&gt; &amp;nbsp;</p>'
            ),
            array(
                '<img src="a.jpg" alt="a" editor_component="image_link" title="&amp;#62;&amp;#60;img src=b.jpg&amp;#62;" />',
                '<img src="a.jpg" alt="a" editor_component="image_link" title="&amp;#62;&amp;#60;img src=b.jpg&amp;#62;" />'
            ),
            // editor components
            array(
                '<img src="a.jpg" alt="a" editor_component="image_link" data-file-srl="1" link_url="https://example.com/?a=1&amp;b=2" open_window="Y" margin="5" />',
                '<img src="a.jpg" alt="a" editor_component="image_link" data-file-srl="1" link_url="https://example.com/?a=1&amp;b=2" open_window="Y" margin="5" />'
            ),
            array(
                '<img src="a.gif" alt="a" editor_component="image_gallery" gallery_style="list" gallery_align="left" border_thickness="1" border_color="ff0000" bg_color="00ff00" images_list="files/a.jpg files/b.jpg" />',
                '<img src="a.gif" alt="a" editor_component="image_gallery" gallery_style="list" gallery_align="left" border_thickness="1" border_color="ff0000" bg_color="00ff00" images_list="files/a.jpg files/b.jpg" />'
            ),
            array(
                '<img src="a.gif" alt="a" editor_component="poll_maker" poll_srl="12" skin="default" />',
                '<img src="a.gif" alt="a" editor_component="poll_maker" poll_srl="12" skin="default" />'
            ),
            // names which are not in the list of the components
            array(
                '<img src="a.jpg" alt="a" editor_component="image_link" onclick="a()" OnError="a()" ng-init="a()" V-HTML="a" id="a" zz_key="a" widget="content" />',
                '<img src="a.jpg" alt="a" editor_component="image_link" />'
            ),
            array(
                '<div editor_component="not_installed" onclick="a()" zz_key="a">text</div>',
                '<div editor_component="not_installed">text</div>'
            ),
            // link_url is checked like href
            array(
                '<div editor_component="image_link" link_url="javascript:alert(1)">text</div>',
                '<div editor_component="image_link">text</div>'
            ),
            array(
                '<img src="a.jpg" alt="a" editor_component="image_link" LINK_URL="Java&#x09;Script&#58;alert(1)" />',
                '<img src="a.jpg" alt="a" editor_component="image_link" />'
            ),
            array(
                '<div editor_component="image_link" link_url="index.php?mid=a&amp;act=dispLayoutPreview">text</div>',
                '<div editor_component="image_link">text</div>'
            ),
            // issue #2278, #2236
            array(
                '<a href="https://example.com/">a</a><iframe src="https://www.youtube.com/embed/a" allowfullscreen=""></iframe>',
                '<a href="https://example.com/" rel="nofollow">a</a><iframe src="https://www.youtube.com/embed/a" allowfullscreen=""></iframe>'
            )
        );
    }

    /**
     * @dataProvider provider
     */
    public function testXss($source, $expected)
    {
        $result = removeHackTag($source);
        $this->assertEquals($result, $expected);
    }

    public function testGetRequestUriByServerEnviroment()
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : null;
        $expected = array(
            '/xe/board?page=2&search_keyword=%ED%95%9C//a' => '/xe/board?page=2&search_keyword=%ED%95%9C//a',
            '/a"b<c>' => '/abc',
            '//' => '/',
            '///index.php?mid=a' => '/index.php?mid=a',
            '/"/other.example/' => '/other.example/',
        );
        foreach($expected as $source => $result)
        {
            $_SERVER['REQUEST_URI'] = $source;
            $this->assertSame($result, getRequestUriByServerEnviroment(), $source);
        }
        $_SERVER['REQUEST_URI'] = $uri;
    }
}
