<?php

/**
 * Acumulador del JavaScript de la página, disponible como $javas. Lo agregado con addjs() se emite al final del
 * documento en un solo <script> (empaquetado por nfshutdown()), junto con el JS base del framework (datatables,
 * tomselects, nfNoAutofill...). Pase datos con json_encode(), nunca interpolando texto.
 *
 *   $javas->addjs('toast(' . json_encode($mensaje) . ');', 'ready');
 */
class Javas
{
	/** @var array{general: string, resize: string, ready: string, scroll: string, initializecomponent: string, ready2: string} Código por sección. */
	public array $js; // =['general'=>'','resize'=>'','ready'=>''];

	/** @var bool true cuando ya se imprimió (__toString solo emite una vez). */
	public bool $flushed = false;

	/** @var array<string, string> HTML adicional antes del <script> final. */
	public array $docend = [];

	public function __construct()
	{
		$this->js = ['general' => '', 'resize' => '', 'ready' => '', 'scroll' => '', 'initializecomponent' => '', 'ready2' => ''];
		// $this->docend=[];
	}

	/**
	 * Agrega código a una sección: 'general' (se ejecuta al cargar el script), 'ready' (DOMContentLoaded / jQuery
	 * ready), 'resize' (al cambiar el tamaño de la ventana, con retardo de 100 ms) o 'scroll'. 'initializecomponent' y
	 * 'ready2' se ejecutan en el ready, antes y después de 'ready'.
	 *
	 * @param string $jss Código JavaScript.
	 * @param 'general'|'ready'|'resize'|'scroll'|'initializecomponent'|'ready2' $seccion
	 * @return void
	 */
	public function addjs($jss, $seccion = 'general')
	{
		$this->js[$seccion] = ($this->js[$seccion] ?? '') . $jss;
	}

	/**
	 * @global class_nframework $nframework
	 * @global string $csrftoken
	 * @return string <script> con todo el JS acumulado; '' si ya se imprimió.
	 */
	public function __toString(): string
	{
		global $nframework, $csrftoken;
		$lng = $nframework->language;
		if (! $this->flushed) {
			$this->flushed = true;

			/*$("input[data-custom-buttons=\'customCalendarButton\']").datetimepicker({
                  format:\'Y-m-d H:i\',mask:false,lang:\'es\'
              });*/

			$javasonce = implode("\r\n", array_reverse($nframework->javasonce));

			$js = <<<JS
	    		
	    		var nbacklink="/";
			var datatables=[];
var tomselects=[];
var ajaxdialogs=[];

// El campo de filtro que Metro agrega a los Select (y cualquier input con data-nf-noautofill) no debe mostrar
// el autocompletado ni el autollenado del navegador o de los gestores de contraseñas: se encimaba con la lista.
var nfNoAutofillSelector = '.select .drop-container input, input[data-nf-noautofill]';
var nfNoAutofillValue = (window.chrome || /Chrom(e|ium)\/|Edg\//.test(navigator.userAgent)) ? 'nf-noautofill' : 'off';
function nfNoAutofill(input) {
	if (input.dataset.nfNoautofillDone) { return; }
	input.dataset.nfNoautofillDone = '1';
	// Chrome/Edge ignoran 'off' en campos que parecen de domicilio, nombre o teléfono (los detectan por
	// name, id y etiqueta) y encima muestran su lista; solo desisten con un valor que no reconocen.
	// Firefox sí respeta 'off' y con un valor desconocido mostraría su historial.
	input.setAttribute('autocomplete', nfNoAutofillValue);
	input.setAttribute('autocorrect', 'off');
	input.setAttribute('autocapitalize', 'off');
	input.setAttribute('spellcheck', 'false');
	input.setAttribute('data-lpignore', 'true');      // LastPass
	input.setAttribute('data-1p-ignore', 'true');     // 1Password
	input.setAttribute('data-bwignore', 'true');      // Bitwarden
	input.setAttribute('data-form-type', 'other');    // Dashlane
	// Sin name a propósito: dentro de un formulario se enviaría junto con los datos.
}
function nfNoAutofillIn(root) {
	if (!root || !root.querySelectorAll) { return; }
	if (root.matches && root.matches(nfNoAutofillSelector)) { nfNoAutofill(root); }
	root.querySelectorAll(nfNoAutofillSelector).forEach(nfNoAutofill);
}
(function () {
	function start() {
		nfNoAutofillIn(document.body);
		// Los Select se crean también después (diálogos, AJAX, Select con 'ajax'): se vigila el DOM.
		new MutationObserver(function (mutations) {
			mutations.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType === 1) { nfNoAutofillIn(n); } }); });
		}).observe(document.body, { childList: true, subtree: true });
		// Respaldo: al enfocar, por si el campo se creó de otra forma.
		document.addEventListener('focusin', function (e) {
			if (e.target.matches && e.target.matches(nfNoAutofillSelector)) { nfNoAutofill(e.target); }
		}, true);
	}
	if (document.body) { start(); } else { document.addEventListener('DOMContentLoaded', start); }
})();
{$this->js['general']}


function nfWindowResize() {
{$this->js['resize']}
};
var nfWindowResizeTimer;
$(window).resize(function() {
    clearTimeout(nfWindowResizeTimer);
    nfWindowResizeTimer = setTimeout(nfWindowResize, 100);
});


const lightThemeVars = {
    '--button-background': '##ebebeb',
    '--button-background-hover': '#dadada',
    '--button-color': '#ebebeb',
    '--button-border-color': '#191919',
    
    '--logo-background': '#f6f6f6',
    '--logo-color': '#292826',
    'accent-color': '292826',
    'caret-color': '292826'
}
//.dark-side {
const darkThemeVars = {
    '--button-background': '#2b2d30',
    '--button-background-hover': '#333439',
    '--button-color': '#f3fcff',
    '--button-border-color': '#4e5157',
    '--logo-background': '#2c2d30',
    '--logo-color': '#faf5f5',
    'accent-color': '292826',
    'caret-color': '292826'
}

Object.entries(lightThemeVars).forEach(([key, value]) => {
  //document.documentElement.style.setProperty(key, value);
});

// Apply to .dark-side (dark theme container)
const darkContainer = document.querySelector('.dark-side');
if (darkContainer) {
  Object.entries(darkThemeVars).forEach(([key, value]) => {
	//darkContainer.style.setProperty(key, value);
  });
}

function toggleTheme() {
  const body = document.body;
  body.classList.toggle('dark-side');
  // Optionally, you can also toggle a class on the button itself for styling
  const themeToggleButton = document.getElementById('theme-toggle-button');
  if (themeToggleButton) {
	themeToggleButton.classList.toggle('active');
  }
}

function nfonFormError(form, errors) {
    console.log("Form has errors:", errors);	
	var msg=' {$lng['error_validation']} <br>';		
	let labelsids={};
	$.each(form, function(){				
		var minput=this.input;
		var label=$('label[for=\''+minput.id+'\']').text();
		var labelid=minput.id;
		if (minput.hasAttribute("labelid")){
			label=$('label[id=\''+minput.getAttribute('labelid')+'\']').text();
			labelid=minput.getAttribute('labelid');
		}
		console.log(label);
		msg=label  +'<br>';
		for (const [i, value] of this.errors.entries()){
			console.log(value);			
			switch(value){
				case 'pattern':
					msg+='-{$lng['pattern']} ' + minput.pattern + '<br>';
					break;
				case 'required':
					msg+='-{$lng['required']}<br>';
					break;
			}
		};
		if(!labelsids.hasOwnProperty(labelid)){			
			labelsids[labelid]=msg;
		}
	});	
	msg=Object.values(labelsids).join("<br>");
	toast(msg,null,5000);
}
function nfHide(element){
	element.hide();
	if (element.hasAttribute("required")){
		element.removeAttribute("required");	
		metro.validation.reset(element);
	}
}
function nfShow(element){
	element.show();
	if (element.hasAttribute("data-required")){
		element.setAttribute("required",true);	

	}
}

function syscalls() {
    $.ajax({
      url: "/nframework/kernel.php", // URL to send the request to
      type: "GET", // Type of request (GET or POST)
      success: function(result){
	      console.log(result);
	    if (result.hasOwnProperty("pids")){
	        console.log("pids");
	        $(".bg_process").each(function() {
				var pid=$(this).attr("id").substring(10);
				if (!result.pids.hasOwnProperty(pid)){
					var icon = $(this).find("span");
					icon.removeClass("mif-stop");
					icon.addClass("mif-play");
				}
			});	
	    }else{
			$(".bg_process").each(function() {
				var icon = $(this).find("span");
				icon.removeClass("mif-stop");
				icon.addClass("mif-play");
			});
	    }
      },
      error: function(xhr, status, error){
        console.error("Error: " + error); // Handle any errors
      }
    });
}
//setInterval(syscalls, 10000);


$(window).scroll(function(){
{$this->js['scroll']}
});


function speak(text,callback){
	  if ('speechSynthesis' in window) {
	  	var u = new SpeechSynthesisUtterance();
    u.text = text;
    u.lang = 'es-MX';
    u.onend = function () {
        if (callback) {
            callback();
        }
    };
    u.onerror = function (e) {
        if (callback) {
            callback(e);
        }
    };
    speechSynthesis.speak(u);
	  } else {
	    console.log("Oops! Your browser does not support HTML SpeechSynthesis.")
	  }
}
const dialogLoading = document.querySelector("#dialogLoading");
//const showButton = document.querySelector("dialog + button");

$("#dialogCancel").on("click", function(){
  dialogLoading.close();
});

$(document).ready(function() {


	$.extend(jQuery.expr.pseudos, {
	  'containsi': function(elem, i, match, array)
	  {
	    return (elem.textContent || elem.innerText || '').toLowerCase()
	    .indexOf((match[3] || "").toLowerCase()) >= 0;
	  }
	});
    window.addEventListener("keyup", function(e){
	    if(e.keyCode == 27)
	    window.location.href=nbacklink;
    }, false);
    
    $("input[data-role='spiner']").spinner();
    $("div[data-role-aux='file-progress-bar']").hide();
    $("input[data-sequential-uploads='true']").each(function( index ) {
		var mid=$(this).attr("id");
	    $.ajax({
			url: '/nframework/uploadfile.php',
			method:"POST",
			data: "mid="+mid, 
			dataType: 'json',
			success: function(data) {
				// inputFile/inputFiles cargan su propia lista y muestran sus errores (nfFileUploads).
				if (window.nfFileUploads && nfFileUploads[mid]) { return; }
				nfFileMakeTable(mid, data);
			}
		});
    });
    $("input[uppercase='true']").each(function(index){
      this.addEventListener("keypress", forceKeyPressUppercase, false);
    });
     $("input[lowercase='true']").each(function(index){
      this.addEventListener("keypress", forceKeyPressLowercase, false);
    });
  
	
	$('.nfinfoicon').click(function() {
	 var content=$(this).attr('content');
	  Metro.infobox.create(content);
	});
	
	$(".ajaxform").submit(function(e) {
	    var form=$(this);
	    var url = form.attr( "action" );; // the script where you handle the form input.
	    var f=form.attr("data-on-success");
	    if (f === undefined || f === null) {
	    	f="nAjaxFormDone"
	    }
	    $.ajax({
			type: "post",
			url: url,
			beforeSend: function(xhr) { 
		  	  xhr.setRequestHeader("X-CSRF-Token", "{$csrftoken}"); 
			}, 
			data: form.serialize(), // serializes the forms elements.
			success: function(data){
			   	Metro.utils.callback(f,[data]);
			},
			error:function(jqXHR, textStatus) {
				  alert( "Request failed: " + textStatus );
			}
		});
		
	    e.preventDefault(); // avoid to execute the actual submit of the form.
	});
	$(".ajaxform2").submit(function(e) {
	    var form=$(this);
	    var url = form.attr( "action" );; // the script where you handle the form input.
	    var f=form.attr("data-on-success");
	    if (f === undefined || f === null) {
	    	f="nAjaxFormDone"
	    }
	    $.ajax({
			type: "post",
			url: url,
			data: form.serialize(), // serializes the forms elements.
			success: function(data){
			   	Metro.utils.callback(f,[data]);
			},
			error:function(jqXHR, textStatus) {
				  //alert( "Request failed: " + textStatus );
				  toast("Datos Guardados.");
			}
		});
		
	    e.preventDefault(); // avoid to execute the actual submit of the form.
	});
	$(".secureop").click(function() {
		var op = $(this).closest("form").find("input[name=\"op\"]");
		op.val($(this).val());
	});
	 {$javasonce}
	 {$this->js['initializecomponent']}
	 {$this->js['ready']}
	 {$this->js['ready2']}
	 nfWindowResize();
});
JS;

			/*

            jQuery.datetimepicker.setLocale(\''.$nframework->langshort.'\');
               $(\'.datetimepicker2date\').datetimepicker({
              timepicker:false,
function onFormError(form, errors) {
    console.log("Form has errors:", errors);
}

              format:\'Y-m-d\',
               i18n:{
              '.$nframework->langshort.':{
               months:'.json_encode($nframework->languages[$nframework->lang]['calendar']['months']).',
               dayOfWeek:'.json_encode($nframework->languages[$nframework->lang]['calendar']['days']).'
              }
             },
            });
                $(".ui-spinner").addClass("w-100");

            });

            */

			// $packer = new Tholu\Packer\Packer($js, 'Normal', true, false, true);
			// $packed_js = $packer->pack();
			return implode("\r\n", array_reverse($this->docend)) . '
<script>
' . $js . ' 
</script>';
		} else {
			return '';
		}
	}
}
