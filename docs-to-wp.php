<?php
/*
Plugin Name: Docs to WP
Description: Use Google Docs to create content and move it into WordPress for publishing.
Author: William P. Davis, Travis Weston, Bangor Daily News
Author URI: http://dev.bangordailynews.com/
Plugin URI: https://github.com/bangordailynews/Docs-to-WordPress
Version: 2.0.0-bdn
License: GPL v2 - http://www.gnu.org/licenses/old-licenses/gpl-2.0.html
*/

require_once( dirname(__FILE__) . '/wrAPI/wrAPI.php' );
require_once( dirname(__FILE__) . '/options.php' );
require_once( dirname(__FILE__) . '/options-ajax.php' );
require_once( dirname(__FILE__) . '/purifier/HTMLPurifier.standalone.php' );

class Docs_To_WP {

	private $_cached_token = null;

	public function __construct() {

		do_action('pre_docs_to_wp_construct');

		$this->_drive = wrAPI::create('Google_Drive');
		$this->_auth = wrAPI::create('Google_Auth');

		/* If you have a hardcoded origin and destination, force that here, and update options page to reflect as much. */
		if( defined('DOCSTOWP_ORIGIN') ) 
			update_option('docs_to_wp_origin', DOCSTOWP_ORIGIN);
		
		if( defined('DOCSTOWP_DESTINATION') )
			update_option('docs_to_wp_target', DOCSTOWP_DESTINATION);

		$this->_register_hooks();

		do_action('post_docs_to_wp_construct');
		
	}

	public function registerMenu(){

		$this->_options = new Docs_To_WP_Options( $this->_auth, $this->_drive );

	}

	public function startTransfer() {

		$files = $this->_getFilesFromFolder();
		if( !is_array( $files ) )
			return array();

		$posts = array();

		foreach( $files as $file ) {

			$file = $this->_getFile( $file->id );

			if ( ! $file )
				continue;

			$html = $this->_getHTML( $file );

			if( $html === false )
				continue;

			$content = $this->_cleanDoc( $html );

			$post_array = $this->_insertToWP( $file->name, $content, $this->_getParentName( $file->id ), $this->_getAuthorUsername( $file->owners ), $file->id );

			if( $post_array === false )
				continue;

			$posts[] = $post_array;

			$this->_moveToDestination( $file->id );

		}

		return $posts;
		
	}

	public function setupNotice() {

		if( get_option( 'docs_to_wp_client_id' ) && get_option( 'docs_to_wp_client_secret' ) )
			return;
	
		echo '<div class="error"><p>Docs To WP Requires you to <a href="https://console.developers.google.com/project">Create a Google API Project</a> and enter the details <a href="' . admin_url( 'options-general.php?page=docs_to_wp' ) . '">in the options page</a>.</p></div>';
	
	}

	private function _getWPUser( $login ){

		return get_user_by( 'login', $login ) ?: false;

	}	

	private function _moveToDestination( $id ){

		$this->_auth();
		$origin = get_option( 'docs_to_wp_origin' );
		$target = get_option( 'docs_to_wp_target' );
		$this->_drive->__call( 'patch', array(
			'/files/' . $id . '?addParents=' . $target . '&removeParents=' . $origin,
			'{}',
		) );

	}

	private function _cleanDoc( $raw ) {

		$purifier = $this->_initPurifier();
			
		//New domDocument and xPath to get the content
		$dom= new DOMDocument();
		$dom->loadHTML( $raw );

		$xpath = new DOMXPath($dom);
		
		//Strip away the headers
		$dirty_html = $dom->saveXml( $xpath->query('/html/body')->item(0) );
		$dirty_html = apply_filters( 'pre_docs_to_wp_purify', $dirty_html );
			
		//Run that through the purifier
		if( $purifier instanceof HTMLPurifier )
			$clean_html = $purifier->purify( $dirty_html );
		else
			$clean_html = $dirty_html;

		/* 
			If you overrode the instance type in docs_to_wp_purifier_filter, 
			you will need to activate it in docs_to_wp_custom_purifier.
		*/
		return apply_filters( 'docs_to_wp_custom_purifier', $clean_html );

	}

	private function _getParentName( $id ){

		$this->_auth();
		$response = $this->_drive->get('/files/' . $id . '?fields=parents');

		if ( ! empty( $response->parents ) ) {
			$this->_auth();
			$parent = $this->_drive->get('/files/' . $response->parents[0] . '?fields=name');
			return $parent->name;
		}

		return '';

	}

	private function _getAuthorUsername( $owners ){

		$owner = $owners[0];
		list( $owner, $devnull ) = explode('@', $owner->emailAddress);
		return $owner;

	}

	private function _insertToWP( $title, $content, $parentName, $author, $docID ) {
	
		$cats = array( $parentName );
		$post_id = $this->_publish( $title, $content, $author, $cats, array( '_gdocID' => $docID ) );

		if( $post_id === false )
			return false;

		return array( 'post_id' => $post_id, 'gdoc_id' => $docID );

	}

	private function _publish( $title, $content, $author = false, $categories = false, $custom_fields = false ) {
		
		//Find out if we are creating a draft or updating a doc
		$post_id = $this->_postExistsByMeta( '_gdocID', $custom_fields[ '_gdocID' ] );
		
		//Find out if the collections the doc is in matches any categories
		$cats = array();
		foreach ( $categories as $category ) {
			$cat = term_exists( $category, 'category' );
			if( !empty( $cat ) )
				$cats[] = $cat['term_id'];
			if( empty( $cats ) )
				$cats[] = get_option('default_category');
		}
			
		//If the username in gdocs matches the username in WordPress, it will automatically apply the correct username
		$author_data = $this->_getWPUser( $author );

		$post_array = array(
			'post_title' => $title,
			'post_content' => $content,
			'custom_fields' => $custom_fields,
			'post_category' => $cats,
		);

		if ( $post_id ) {
			$post_array['ID'] = $post_id;
		}
		if ( $author_data ) {
			$post_array['post_author'] = $author_data->ID;
		}
	
	
		//If you want all posts to be auto-published, for example, you can add a filter here
		$post_array = apply_filters( 'pre_docs_to_wp_insert', $post_array );
		
		if ( ! empty( $post_array['ID'] ) ) {
			$post_id = wp_update_post( $post_array, true );
			if ( is_wp_error( $post_id ) ) {
				error_log( '[docs-to-wp] Update failed: ' . $post_id->get_error_message() );
				return false;
			}
		} else {
			$post_id = wp_insert_post( $post_array, true );
			if ( is_wp_error( $post_id ) ) {
				error_log( '[docs-to-wp] Insert failed: ' . $post_id->get_error_message() );
				return false;
			}
		}
		
		//Update post meta, including the _gdocID field
		if ( ! empty( $post_array['custom_fields'] ) ) {
			foreach( $post_array['custom_fields'] as $key => $value )
				update_post_meta( $post_id, $key, $value );
		}

		return $post_id;
		
	}

	private function _initPurifier() {
	
		$purifier = new HTMLPurifier(); // Create default Purifier.
		return apply_filters( 'docs_to_wp_purifier_filter', $purifier ); // Allow customization of purifier
	
	}

	private function _getFile( $id ) {

		$this->_auth();
		$response = $this->_drive->get('/files/' . $id);

		if( isset( $response->trashed ) && !empty( $response->trashed ) )
			return false;

		return $response;

	}

	private function _getHTML( $response ){

		$this->_auth();
		$url = 'https://www.googleapis.com/drive/v3/files/' . $response->id . '/export?mimeType=text/html';
		$page = $this->_drive->downloadFile( $url );

		return $page;

	}

	private function _getFilesFromFolder() {

		$this->_auth();
		$folder_id = get_option( 'docs_to_wp_origin' );
		$query = urlencode( "'{$folder_id}' in parents and trashed = false" );
		$response = $this->_drive->get( '/files?q=' . $query . '&fields=files(id,name)' );

		return is_array( $response->files ) ? $response->files : false;

	}

	private function _auth() {

		if ( ! $this->_cached_token ) {
			$response = $this->_auth->refresh(
				get_option( 'docs_to_wp_refresh_token' ),
				get_option( 'docs_to_wp_client_id' ),
				get_option( 'docs_to_wp_client_secret' )
			);

			$this->_cached_token = $response->access_token;
			update_option( 'docs_to_wp_auth_token', $this->_cached_token );
		}

		$this->_drive->connect( array(
			'access_token' => $this->_cached_token,
			'token_type' => 'Bearer'
		));

	}

	private function _register_hooks(){

		do_action('pre_docs_to_wp_register_hooks');

		add_action( 'admin_notices', array( $this, 'setupNotice' ) );
		add_action( 'admin_menu', array( $this, 'registerMenu' ) );

		do_action('post_docs_to_wp_register_hooks');

	}

	private function _postExistsByMeta( $key, $value ) {
		global $wpdb;

		$query = "SELECT post_id FROM " . $wpdb->postmeta . " WHERE meta_key = %s AND meta_value = %s";
		$return = $wpdb->get_var( $wpdb->prepare( $query, $key, $value ) );
		return !empty( $return ) ? $return : false;

	}

}

$docs_to_wp = new Docs_To_WP();
